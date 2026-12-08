import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

from catalog_pipeline import artifact_jobs as artifacts, jobs
from steam_rankings import SOURCES


class RankingFinalizerTests(unittest.TestCase):
    def setUp(self):
        self.original = Path.cwd()
        self.directory = tempfile.TemporaryDirectory()
        os.chdir(self.directory.name)
        self.environment = patch.dict(os.environ, {
            'STEAM_SYNC_TOKEN': 'test-secret-only-'*4, 'GITHUB_RUN_ID': '123',
            'GITHUB_SHA': 'a'*40, 'GITHUB_RUN_ATTEMPT': '1'})
        self.environment.start()
        self.plan = {'cycle': 56, 'provider': 'steam', 'delivery': 'artifact-v1',
                     'workers': 60, 'tags': {}, 'github': jobs.provenance()}
        Path('pipeline-plan.json').write_text(json.dumps(self.plan))
        Path('known.jsonl').write_text('"steam:1"\n')
        for slot in range(60):
            directory = Path('results')/str(slot);directory.mkdir(parents=True)
            partition = directory/'rankings.json'
            partition.write_text(json.dumps({'slot': slot, 'pages': []}))
            manifest = directory/'manifest.json'
            manifest.write_text(json.dumps({
                'cycle': 56, 'provider': 'steam', 'slot': slot, 'state': 'collected',
                'plan_sha256': artifacts.digest('pipeline-plan.json'),
                'rankings_sha256': artifacts.digest(partition), 'github': jobs.provenance()}))
            artifacts.pack({'manifest.json': manifest, 'rankings.json': partition},
                           directory/'ranking.enc', f'ranking-part/56/steam/{slot}')
        self.assembled = {'files': {source: {'1': 1, '2': 3} for source in SOURCES},
                          'totals': {source: 3 for source in SOURCES},
                          'finished': 1800000000, 'skipped': {}}

    def tearDown(self):
        self.environment.stop()
        os.chdir(self.original)
        self.directory.cleanup()

    def test_sixty_partitions_resolve_new_identity_and_preserve_positions_with_budget(self):
        clock = [1000.0]
        def assemble(folder, deadline):
            self.assertEqual(deadline, 3700.0)
            clock[0] = deadline-10  # A slow verification must leave resolution time.
            return self.assembled
        def resolve(packages, known, deadline):
            self.assertEqual(packages, ['steam:2'])
            self.assertEqual(known, [])
            self.assertGreaterEqual(deadline-clock[0], 600)
            return ({'steam:2': {'appid': 2, 'name': 'New ranked game'}},
                    {'steam:2': {'appid': 2}}, {}, 1800000001)
        with patch.object(jobs, 'read_plan', return_value=self.plan), \
             patch('steam_rankings.assemble', side_effect=assemble), \
             patch('catalog_pipeline.steam_discovery.SteamDiscovery.resolve', side_effect=resolve), \
             patch.object(artifacts.time, 'monotonic', side_effect=lambda: clock[0]):
            artifacts.rankings(56)
        artifacts.unpack('result.enc', 'decoded', 'results/56/steam/60', {'manifest.json', 'commands.jsonl'})
        commands = [json.loads(line)['request'] for line in Path('decoded/commands.jsonl').read_text().splitlines()]
        self.assertEqual([row['action'] for row in commands], ['ranking-resolve']+['ranking-publish']*3)
        for command in commands[1:]:
            self.assertEqual(command['snapshot']['entries'], [
                {'package': 'steam:1', 'position': 1}, {'package': 'steam:2', 'position': 3}])

    def test_missing_list_never_publishes_partial_rankings(self):
        self.assembled['skipped'] = {'popularwishlistfile': 'verification timed out'}
        with patch.object(jobs, 'read_plan', return_value=self.plan), \
             patch('steam_rankings.assemble', return_value=self.assembled):
            with self.assertRaisesRegex(ValueError, 'All three ranking lists'):
                artifacts.rankings(56)
        self.assertFalse(Path('result.enc').exists())


if __name__ == '__main__':
    unittest.main()
