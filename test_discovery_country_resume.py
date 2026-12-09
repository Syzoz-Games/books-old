import json
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
from catalog_pipeline.discovery import PlayDiscovery
from catalog_pipeline import artifact_jobs,jobs

class DiscoveryCountryResumeTests(unittest.TestCase):
    def test_partial_evidence_survives_discovery_retry_result(self):
        package='com.example.pending'
        evidence={'schema':1,'package':package,'version':'2026/01','markets':{'US':{'state':'not_found','checked_at':123}}}
        error={'code':'play_country_unconfirmed','checked_at':123,'country_availability':evidence}
        worker=PlayDiscovery(1,lambda *a:None,clock=lambda:0,sleep=lambda _:None,
                             fetch=lambda *a,**kw:({}, {package:error}))
        records,excluded,deferred=worker.resolve([package],500)
        self.assertEqual((records,excluded),({},{}))
        self.assertEqual(deferred,{package:error})

    def test_country_snapshot_seeded_before_collection(self):
        old=Path.cwd();original_rpc=jobs.rpc
        checks=[{'package':'com.example.pending','country_availability':{'schema':1}}]
        with tempfile.TemporaryDirectory() as directory,patch.dict(os.environ,{
                'STEAM_SYNC_TOKEN':'fixture-only-'*8,'GITHUB_RUN_ID':'1234',
                'GITHUB_SHA':'a'*40,'GITHUB_RUN_ATTEMPT':'1'}):
            try:
                os.chdir(directory)
                Path('known.jsonl').write_text('')
                assignment={'cycle':56,'provider':'google_play','slot':0,'claims':[],'retries':[],
                            'known_sha256':artifact_jobs.digest('known.jsonl'),'discovery_country_checks':checks}
                Path('assignment.json').write_text(json.dumps(assignment))
                Path('pipeline-plan.json').write_text(json.dumps({'cycle':56,'provider':'google_play','workers':60,
                    'github':jobs.provenance(),'discovery':{'pages':0},'delivery':'artifact-v1'}))
                events=[]
                def seed(value):
                    self.assertTrue(Path('collection.sqlite').exists())
                    self.assertEqual(value,checks);events.append('seed')
                def collect(*args):events.append('collect');return {'state':'complete'}
                with patch('catalog_pipeline.play_availability.seed_checks',side_effect=seed),patch.object(artifact_jobs,'collect_concurrently',side_effect=collect):
                    artifact_jobs.work(56,'google_play',0,120)
                self.assertEqual(events,['seed','collect'])
            finally:jobs.rpc=original_rpc;os.chdir(old)
