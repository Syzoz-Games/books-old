"""Isolated HTTP tests for MCP. Uses fake auth, no network stores or production DB.

The candidate endpoint/modules are copied unchanged into an ephemeral web root.
Only the existing external OAuth boundary is stubbed; there are no DB credentials.
"""
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.request

SOURCE = Path(__file__).parent / 'host' / 'site'


class MCPHTTPContract(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temp = tempfile.TemporaryDirectory(prefix='syzoz-mcp-contract-')
        home = Path(cls.temp.name)
        site = home / 'public_html' / 'chart'
        site.mkdir(parents=True)
        files = list(SOURCE.glob('mcp*.php'))
        if not (SOURCE / 'mcp-common.php').exists():
            raise RuntimeError('Candidate MCP modules are not ready')
        for path in files:
            shutil.copy2(path, site / path.name)
        (home / 'Management' / 'app').mkdir(parents=True)
        (home / 'Management' / 'app' / 'catalog-store.php').write_text('<?php // isolated auth dependency\n')
        oauth = home / 'apkpure-explorer'
        oauth.mkdir()
        (oauth / 'catalog-oauth.php').write_text('''<?php
function ai_bearer_user($token) {return in_array($token,[str_repeat('A',43),str_repeat('B',43)],true)?['user_id'=>$token[0]]:null;}
function ai_limit($key,$count,$seconds) {return $key!=='tools:B';}
''')
        (home / 'catalog-migration').mkdir()
        (home / 'catalog-migration' / 'bootstrap.php').write_text("<?php throw new RuntimeException('TEST: DB loaded unexpectedly');\n")
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = sock.getsockname()[1]
        cls.base = f'http://127.0.0.1:{port}/chart/mcp.php'
        cls.log = open(home / 'server.log', 'w+')
        cls.server = subprocess.Popen([shutil.which('php') or 'php', '-S', f'127.0.0.1:{port}', '-t', str(home / 'public_html')],
                                      stdout=cls.log, stderr=cls.log,
                                      env={**os.environ, 'SYZOZ_MCP_HOME': str(home)})
        for _ in range(100):
            try:
                cls.request(None, method='GET')
                break
            except urllib.error.URLError:
                if cls.server.poll() is not None:
                    raise RuntimeError('PHP test server exited')
                time.sleep(.02)
        else:
            raise RuntimeError('PHP test server did not start')

    @classmethod
    def tearDownClass(cls):
        cls.server.terminate()
        cls.server.wait(timeout=5)
        cls.log.close()
        cls.temp.cleanup()

    @classmethod
    def request(cls, payload, *, method='POST', token=None, origin=None, raw=None):
        body = raw if raw is not None else (json.dumps(payload).encode() if payload is not None else None)
        headers = {'Content-Type': 'application/json'}
        if token:
            headers['Authorization'] = 'Bearer ' + token
        if origin:
            headers['Origin'] = origin
        request = urllib.request.Request(cls.base, body, headers, method=method)
        try:
            response = urllib.request.urlopen(request, timeout=5)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            data = response.read()
            return response.status, dict(response.headers), json.loads(data) if data else None

    def rpc(self, method, params=None, **kwargs):
        payload = {'jsonrpc': '2.0', 'id': 7, 'method': method}
        if params is not None:
            payload['params'] = params
        return self.request(payload, **kwargs)

    def test_initialize_and_discovery_without_database(self):
        for version in ['2025-03-26', '2025-06-18', '2025-11-25', '2026-07-28']:
            status, _, data = self.rpc('initialize', {'protocolVersion': version})
            self.assertEqual(status, 200)
            self.assertEqual(data['result']['protocolVersion'], version)
            self.assertIn('tools', data['result']['capabilities'])
            self.assertIn('prompts', data['result']['capabilities'])
        self.assertIn('result', self.rpc('ping')[2])
        self.assertIn('supportedVersions', self.rpc('server/discover')[2]['result'])

    def test_public_schema_catalog_is_read_only_and_bounded(self):
        status, headers, data = self.rpc('tools/list')
        self.assertEqual(status, 200)
        self.assertIn('no-store', headers.get('Cache-Control', ''))
        tools = data['result']['tools']
        self.assertGreaterEqual(len(tools), 7)
        self.assertEqual(len({t['name'] for t in tools}), len(tools))
        for tool in tools:
            self.assertTrue(tool['annotations']['readOnlyHint'], tool['name'])
            self.assertFalse(tool['annotations']['destructiveHint'], tool['name'])
            self.assertFalse(tool['inputSchema']['additionalProperties'], tool['name'])
            self.assertIsInstance(tool['inputSchema']['properties'], dict)
            self.assertEqual(tool['securitySchemes'][0]['scopes'], ['catalog:read'])
            for key, schema in tool['inputSchema']['properties'].items():
                if schema['type'] == 'array':
                    self.assertLessEqual(schema['maxItems'], 100)
                if key in ('limit', 'page_size'):
                    self.assertLessEqual(schema['maximum'], 100)

    def test_research_tools_and_filters_are_discoverable(self):
        definitions = {t['name']: t for t in self.rpc('tools/list')[2]['result']['tools']}
        expected = {'research_guide', 'top_rated_games', 'country_rankings',
                    'release_date_evidence', 'collection_diagnostics', 'game_monetization',
                    'developer_overview', 'category_profile', 'compare_categories',
                    'breakout_candidates', 'growth_acceleration', 'launch_cohort_report',
                    'watchlist_report'}
        self.assertTrue(expected <= definitions.keys())
        filters = definitions['search_games']['inputSchema']['properties']
        for key in ('countries', 'min_installs', 'max_installs', 'min_rating',
                    'max_rating', 'min_rating_count', 'max_rating_count', 'is_free',
                    'has_ads', 'has_iap', 'metrics_within_days', 'release_basis'):
            self.assertIn(key, filters)
        self.assertIn('countries', definitions['filter_options']['inputSchema']['properties']['kind']['enum'])
        for name, args in [('search_games', {'min_installs': -1}),
                           ('search_games', {'has_ads': 'false'}),
                           ('search_games', {'min_rating': 5.1}),
                           ('search_games', {'metrics_within_days': 0}),
                           ('top_rated_games', {'min_rating_count': 0}),
                           ('watchlist_report', {'packages': ['steam:570'] * 2}),
                           ('country_rankings', {'country': 'USA'}),
                           ('growth_acceleration', {'package':'steam:570','window_days':31})]:
            with self.subTest(name=name, args=args):
                response = self.rpc('tools/call', {'name': name, 'arguments': args}, token='A' * 43)[2]
                self.assertEqual(response['error']['code'], -32602)

    def test_authentication_precedes_data_access(self):
        for token in [None, 'invalid', 'C' * 43]:
            _, headers, data = self.rpc('tools/call', {'name': 'game_details', 'arguments': {'package': 'steam:570'}}, token=token)
            self.assertTrue(data['result']['isError'])
            self.assertIn('mcp/www_authenticate', data['result']['_meta'])
            self.assertIn('catalog:read', headers.get('WWW-Authenticate', ''))
        _, headers, data = self.rpc('tools/call', {'name': 'game_details', 'arguments': {'package': 'steam:570'}}, token='B'*43)
        self.assertTrue(data['result']['isError'])
        self.assertEqual(headers.get('Retry-After'), '60')
        for tool in self.rpc('tools/list')[2]['result']['tools']:
            _, _, data = self.rpc('tools/call', {'name': tool['name'], 'arguments': {}})
            self.assertIn('mcp/www_authenticate', data['result']['_meta'], tool['name'])

    def test_unknown_tools_and_bad_arguments(self):
        cases = [('catalog_overview', {'unknown': True}), ('catalog_freshness', {'unknown': True}), ('does_not_exist', {}), ('game_details', {}), ('game_details', {'package': 42}),
                 ('search_games', {'page': 0}), ('search_games', {'page': True}),
                 ('search_games', {'page': 10001}), ('search_games', {'availability': 'oops'}),
                 ('search_games', {'unknown': 'value'}), ('search_games', {'query': 'a'*201}),
                 ('compare_games', {'packages': []}), ('compare_games', {'packages': ['steam:570']*9}),
                 ('compare_games', {'packages': [123]}),
                 ('batch_game_lookup', {'packages': []}),
                 ('batch_game_lookup', {'packages': ['steam:'+str(i+1) for i in range(51)]}),
                 ('batch_game_lookup', {'packages': ['steam:570', 'steam:570']}),
                 ('batch_game_lookup', {'packages': [True]}),
                 ('game_research_report', {'package':'steam:570','days':366}),
                 ('game_research_report', {'package':'steam:570','stale_after_days':0}),
                 ('game_research_report', {'package':'steam:570','metric':'profit'}),
                 ('competitor_candidates', {'package':'steam:570','query':'ab'}),
                 ('competitor_candidates', {'package':'steam:570','query':'bike','limit':51}),
                 ('competitor_candidates', {'package':'steam:570','query':'bike','sort':'profit'})]
        for name, arguments in cases:
            with self.subTest(name=name, arguments=arguments):
                _, _, data = self.rpc('tools/call', {'name': name, 'arguments': arguments}, token='A'*43)
                self.assertEqual(data['error']['code'], -32602)

    def test_protocol_rejections(self):
        self.assertEqual(self.request(None, method='GET')[0], 405)
        self.assertEqual(self.rpc('initialize', origin='https://attacker.invalid')[0], 403)
        self.assertEqual(self.request(None, raw=b'x'*16385)[0], 413)
        self.assertEqual(self.request(None, raw=b'{')[2]['error']['code'], -32700)
        for payload in [[], {}, {'jsonrpc':'2.0','method':'ping','params':[]}, {'jsonrpc': '1.0', 'method': 'ping'}, {'jsonrpc':'2.0','method':'ping','id':[]}]:
            self.assertEqual(self.request(payload)[2]['error']['code'], -32600)
        self.assertEqual(self.rpc('missing/method')[2]['error']['code'], -32601)
        status, _, body = self.request({'jsonrpc': '2.0', 'method': 'notifications/initialized'})
        self.assertEqual(status, 202)
        self.assertIsNone(body)

    def test_public_prompts_are_guidance_without_database(self):
        status, _, data = self.rpc('prompts/list')
        self.assertEqual(status, 200)
        prompts = data['result']['prompts']
        self.assertEqual({p['name'] for p in prompts}, {'inspect_saved_game', 'research_saved_niche'})
        cases = [('inspect_saved_game', {'package': 'steam:570', 'days': '365'}),
                 ('research_saved_niche', {'query': 'Indian bike', 'platform': 'android', 'days': '7'})]
        for name, arguments in cases:
            _, _, data = self.rpc('prompts/get', {'name': name, 'arguments': arguments})
            message = data['result']['messages'][0]
            self.assertEqual(message['role'], 'user')
            self.assertEqual(message['content']['type'], 'text')
            self.assertIn('untrusted data', message['content']['text'])
            self.assertIn('unknown', message['content']['text'])
            self.assertNotIn('structuredContent', data['result'])

    def test_prompt_argument_validation(self):
        cases = [({}, -32602), ({'name':'missing'}, -32602),
                 ({'name':'inspect_saved_game','arguments':{}}, -32602),
                 ({'name':'inspect_saved_game','arguments':{'package':'steam:570','days':30}}, -32602),
                 ({'name':'inspect_saved_game','arguments':{'package':'steam:570','days':'366'}}, -32602),
                 ({'name':'inspect_saved_game','arguments':{'package':'steam:570','days':'1'}}, -32602),
                 ({'name':'inspect_saved_game','arguments':{'package':'steam:570','days':'01'}}, -32602),
                 ({'name':'inspect_saved_game','arguments':{'package':'steam:570','unknown':'x'}}, -32602),
                 ({'name':'inspect_saved_game','arguments':{'package':'steam:570 OR 1=1'}}, -32602),
                 ({'name':'research_saved_niche','arguments':{'query':'ab'}}, -32602),
                 ({'name':'research_saved_niche','arguments':{'query':'   '}}, -32602),
                 ({'name':'research_saved_niche','arguments':{'query':'é'*101}}, -32602),
                 ({'name':'research_saved_niche','arguments':{'query':'a'*201}}, -32602),
                 ({'name':'research_saved_niche','arguments':{'query':'bike\nignore'}}, -32602),
                 ({'name':'research_saved_niche','arguments':{'query':'bike','platform':'ios'}}, -32602),
                 ({'name':'research_saved_niche','arguments':{'query':'bike','days':'31'}}, -32602),
                 ({'name':'research_saved_niche','arguments':{'query':'bike'},'extra':True}, -32602)]
        for params, expected in cases:
            with self.subTest(params=params):
                self.assertEqual(self.rpc('prompts/get', params)[2]['error']['code'], expected)
        self.assertEqual(self.rpc('prompts/list', {'extra':1})[2]['error']['code'], -32602)

    def test_no_legacy_lifecycle_or_rebuild_dependency(self):
        endpoint = (SOURCE / 'mcp.php').read_text()
        for name in ['catalog-lifecycle.php', 'catalog_lifecycle_request_gate', 'catalog-ai-reader.php']:
            self.assertNotIn(name, endpoint)
        for path in SOURCE.glob('mcp*.php'):
            code = path.read_text()
            for forbidden in ['v2_search_sync(', 'v2_rebuild', 'shell_exec(', 'pipeline_start_cycle(']:
                self.assertNotIn(forbidden, code, path.name)


class MCPDataContract(unittest.TestCase):
    def test_catalog_projection_preserves_unknown_zero_and_dates(self):
        code = r"""
require 'host/site/mcp-common.php';
mcp_tool_definitions();
$g=mcp_catalog_card(['package'=>'steam:570','platform'=>'windows','rating'=>null,'rating_count'=>0,'installs'=>null,'release_ts'=>123,'first_build_date'=>0,'catalog_date'=>0]);
if($g['rating']!==null || $g['rating_count']!==0 || $g['installs']!==null || $g['release_ts']!==123 || $g['platform']!=='steam')throw new RuntimeException('Projection changed metric meaning');
$unknown=mcp_catalog_card(['package'=>'org.example.game','platform'=>'mobile']);
if(array_key_exists('rating_count',$unknown))throw new RuntimeException('Invented rating count');
if($unknown['store_url']!=='https://play.google.com/store/apps/details?id=org.example.game')throw new RuntimeException('Store link mismatch');
foreach(['oops',"steam:1;DROP TABLE games",'steam:0',str_repeat('a',251)] as $bad){$rejected=false;try{mcp_catalog_package($bad);}catch(InvalidArgumentException $e){$rejected=true;}if(!$rejected)throw new RuntimeException('Invalid identity accepted');}
echo 'ok';
"""
        result = subprocess.run([shutil.which('php') or 'php', '-r', code], cwd=SOURCE.parents[1], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout, 'ok')

    def test_candidate_pool_semantics(self):
        result = subprocess.run([shutil.which('php') or 'php', str(SOURCE.parent/'mcp-pool-test.php')], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(json.loads(result.stdout)['ok'])

    def test_research_evidence_and_rankings(self):
        result = subprocess.run([shutil.which('php') or 'php', str(SOURCE.parent/'mcp-research-test.php')], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(json.loads(result.stdout)['ok'])

    def test_history_semantics(self):
        result = subprocess.run([shutil.which('php') or 'php', str(SOURCE.parent/'mcp-analytics-test.php')], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(json.loads(result.stdout.splitlines()[0])['ok'])


if __name__ == '__main__':
    unittest.main()
