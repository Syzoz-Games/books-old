"""Isolated HTTP tests; set PORTAL_AUTH_GUARD to a copied production guard (no config)."""
import http.cookiejar
import json
import os
from pathlib import Path
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parent

@unittest.skipUnless(os.environ.get('PORTAL_AUTH_GUARD'), 'Requires explicit read-only copy of production admin-session.php')
class PortalHTTPBoundary(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temp = tempfile.TemporaryDirectory(prefix='portal-boundary-')
        cls.root = Path(cls.temp.name)
        app = cls.root/'Management/app'; public = cls.root/'Management/public'
        app.mkdir(parents=True); public.mkdir()
        for folder in ('catalog-migration', 'apkpure-explorer'):(cls.root/folder).mkdir()
        shutil.copyfile(os.environ['PORTAL_AUTH_GUARD'], app/'admin-session.php')
        shutil.copyfile(ROOT/'host/portal/public/sync-data.php', public/'sync-data.php')
        shutil.copyfile(ROOT/'host/portal/app/pipeline-control.php', app/'pipeline-control.php')
        config = {'demo':True, 'database':str(cls.root/'auth.sqlite'), 'sync_source_directory':str(cls.root)}
        # Explicit isolated configuration; no server credentials or production database access.
        (cls.root/'Management/config.local.php').write_text('<?php return json_decode('+repr(json.dumps(config))+',true);')
        db=sqlite3.connect(config['database']);db.executescript('CREATE TABLE admins(id TEXT,email TEXT,password TEXT); INSERT INTO admins VALUES(\'1\',\'fixture@example.test\',\'fixture-hash\'); CREATE TABLE audit(id,actor,action,target,detail,created_at);');db.close()
        (public/'fixture-login.php').write_text("<?php require '../app/admin-session.php'; $c=\\SyzozManagementAuth\\configuration(); \\SyzozManagementAuth\\transport($c); \\SyzozManagementAuth\\start($c); $_SESSION['admin']='1'; $_SESSION['auth_version']=hash('sha256','fixture-hash'); $_SESSION['started']=time(); $_SESSION['last_active']=time(); echo json_encode(['csrf'=>$_SESSION['csrf']]);")
        (cls.root/'catalog-migration/bootstrap.php').write_text("<?php class FixturePDO extends PDO {function __construct(){parent::__construct('sqlite::memory:');} function exec(string $s):int|false{return str_starts_with($s,'SET SESSION ')?0:parent::exec($s);}} function catalog_v2_db(){static $db;return $db??=$db=new FixturePDO();}")
        (app/'pipeline-status.php').write_text("<?php function management_pipeline_controller_report($p){return [];} function management_pipeline_status($d,$r){return ['schema'=>2,'paused'=>true];}")
        (app/'catalog-store.php').write_text('<?php // Isolated requestguard fixture; no external storage.')
        (cls.root/'apkpure-explorer/request-guard.php').write_text("<?php function guard_request($a,$b){}")
        (cls.root/'catalog-migration/pipeline-control-state.php').write_text("<?php function pipeline_set_paused($db,$paused){return ['paused'=>$paused,'cycle_preserved'=>true];}")
        with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        cls.base=f'http://127.0.0.1:{port}/'
        cls.server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(public)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        for _ in range(50):
            try:urllib.request.urlopen(cls.base+'fixture-login.php',timeout=1).close();break
            except OSError:time.sleep(.05)
        else:raise RuntimeError('Fixture server failed')
    @classmethod
    def tearDownClass(cls):cls.server.terminate();cls.server.wait(timeout=5);cls.temp.cleanup()
    def setUp(self):
        self.client=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        with self.client.open(self.base+'fixture-login.php') as r:self.csrf=json.load(r)['csrf']
    def request(self,method='GET',path='sync-data.php',body=None,headers=None,anonymous=False):
        req=urllib.request.Request(self.base+path,data=body,method=method,headers=headers or {})
        opener=urllib.request.build_opener() if anonymous else self.client
        try:r=opener.open(req,timeout=3)
        except urllib.error.HTTPError as e:r=e
        with r:return r.status,dict(r.headers),json.load(r)
    def post(self,body,csrf=True,content='application/json'):
        headers={'Content-Type':content}
        if csrf:headers['X-CSRF-Token']=self.csrf
        return self.request('POST',body=body,headers=headers)
    def test_unauthorized(self):self.assertEqual(self.request(anonymous=True)[0],401)
    def test_status_is_read_only_and_private(self):
        code,headers,data=self.request();self.assertEqual(code,200);self.assertEqual(data['schema'],2);self.assertIn('no-store',headers['Cache-Control']);self.assertNotIn('action_result',data)
    def test_csrf_required(self):self.assertEqual(self.post(b'{"action":"pause"}',csrf=False)[0],403)
    def test_json_type_and_size(self):
        self.assertEqual(self.post(b'{}',content='text/plain')[0],415)
        self.assertEqual(self.post(b' '*8193)[0],400)
    def test_methods_and_invalid_json(self):
        self.assertEqual(self.request('DELETE')[0],405)
        self.assertEqual(self.post(b'{')[0],400)
        self.assertEqual(self.post(b'[]')[0],400)
    def test_get_cannot_control(self):self.assertEqual(self.request(path='sync-data.php?action=resume')[0],400)
    def test_legacy_actions_rejected(self):
        for action in ('reset','start','stop','play_discover','rankings'):
            self.assertEqual(self.post(json.dumps({'action':action}).encode())[0],400)
        self.assertEqual(self.post(b'{"action":"pause","provider":"steam"}')[0],400)
    def test_permitted_action_routing_in_fixture_only(self):
        code,_,data=self.post(b'{"action":"pause"}');self.assertEqual(code,200);self.assertTrue(data['action_result']['paused']);self.assertTrue(data['action_result']['cycle_preserved'])

if __name__=='__main__':unittest.main()
