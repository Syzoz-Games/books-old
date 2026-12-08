import hashlib
import json
import os
from pathlib import Path
import shutil
import tempfile
from threading import Event
import unittest
from unittest.mock import patch

from catalog_pipeline import artifact_jobs, jobs


class ArtifactWorkerTests(unittest.TestCase):
    def test_game_failure_stops_background_ranking_lane(self):
        started=Event();stopped=Event()
        def rankings(*args,**kwargs):
            started.set()
            self.assertTrue(kwargs['cancel_event'].wait(2),'Failed game collector left ranking lane running')
            stopped.set()
        def games(*args,**kwargs):
            self.assertTrue(started.wait(2))
            raise OSError('Game collection failed')
        with patch('steam_rankings.worker',side_effect=rankings),patch.object(jobs,'work',side_effect=games):
            with self.assertRaisesRegex(OSError,'Game collection failed'):
                artifact_jobs.collect_concurrently(56,'steam',0,120)
        self.assertTrue(stopped.is_set())

    def test_rankings_and_games_start_concurrently(self):
        rankings_started=Event();games_started=Event()
        def rankings(*args,**kwargs):
            rankings_started.set()
            self.assertTrue(games_started.wait(2),'Games waited for ranking completion')
        def games(*args,**kwargs):
            games_started.set()
            self.assertTrue(rankings_started.wait(2),'Rankings did not start alongside games')
            self.assertIs(kwargs['rankings_external'],True)
            return {'state':'complete'}
        with patch('steam_rankings.worker',side_effect=rankings),patch.object(jobs,'work',side_effect=games):
            self.assertEqual(artifact_jobs.collect_concurrently(56,'steam',0,120),{'state':'complete'})

    def test_steam_finalizer_partition_does_not_include_catalog_journal(self):
        old=Path.cwd();original_rpc=jobs.rpc
        with tempfile.TemporaryDirectory() as directory,patch.dict(os.environ,{
            'STEAM_SYNC_TOKEN':'test-secret-'*8,'GITHUB_RUN_ID':'1234','GITHUB_SHA':'a'*40,'GITHUB_RUN_ATTEMPT':'1'}):
            try:
                os.chdir(directory)
                Path('known.jsonl').write_text('')
                assignment={'cycle':56,'provider':'steam','slot':0,'claims':[],'retries':[],
                            'known_sha256':artifact_jobs.digest('known.jsonl')}
                Path('assignment.json').write_text(json.dumps(assignment))
                Path('pipeline-plan.json').write_text(json.dumps({'cycle':56,'provider':'steam','workers':60,
                    'github':jobs.provenance(),'discovery':{'pages':0},'delivery':'artifact-v1','tags':{}}))
                def collector(*args,**kwargs):
                    jobs.RANKS.mkdir(exist_ok=True)
                    (jobs.RANKS/'worker-0.json').write_text('{"partition":"fixture"}')
                    return {'state':'complete'}
                with patch.object(jobs,'work',side_effect=collector),patch('steam_rankings.worker'):
                    artifact_jobs.work(56,'steam',0,120)
                result=artifact_jobs.unpack('result.enc','decoded','results/56/steam/0',{'manifest.json','commands.jsonl'})
                ranking=artifact_jobs.unpack('ranking.enc','partition','ranking-part/56/steam/0',{'manifest.json','rankings.json'})
                self.assertEqual(result,{'manifest.json','commands.jsonl'})
                self.assertEqual(ranking,{'manifest.json','rankings.json'})
                manifest=json.loads(Path('partition/manifest.json').read_text())
                self.assertEqual(manifest['rankings_sha256'],artifact_jobs.digest('partition/rankings.json'))
            finally:
                jobs.rpc=original_rpc;os.chdir(old)

    def test_completed_upload_and_retry_do_not_refetch_staged_games(self):
        old=Path.cwd();original_rpc=jobs.rpc
        with tempfile.TemporaryDirectory() as directory,patch.dict(os.environ,{
            'STEAM_SYNC_TOKEN':'test-secret-'*8,'GITHUB_RUN_ID':'1234','GITHUB_SHA':'a'*40,'GITHUB_RUN_ATTEMPT':'1'}):
            try:
                os.chdir(directory)
                Path('known.jsonl').write_text('"com.test.game"\n')
                claim={'state':'claimed','cycle':56,'provider':'google_play','batch':60,
                       'lease_token':'b'*64,'games':[{'package':'com.test.game'}]}
                assignment={'cycle':56,'provider':'google_play','slot':0,'claims':[claim],'retries':[],
                            'known_sha256':artifact_jobs.digest('known.jsonl')}
                Path('assignment.json').write_text(json.dumps(assignment))
                plan={'cycle':56,'provider':'google_play','workers':60,'github':jobs.provenance(),
                      'discovery':{'pages':0},'delivery':'artifact-v1'}
                Path('pipeline-plan.json').write_text(json.dumps(plan))
                fetched=[]
                def collector(*args,**kwargs):
                    base={'schema':2,'cycle':56,'provider':'google_play'}
                    claim=jobs.rpc({**base,'action':'claim'},45)
                    if claim['state']=='claimed':
                        fetched.append(claim['batch'])
                        receipt=jobs.rpc({**base,'action':'submit','batch':60,'lease_token':'b'*64,
                                          'records':{'com.test.game':{'play':{'rating_count':0},'is_free':False}}},45)
                        self.assertEqual(receipt['state'],'staged')
                    return {'state':'complete'}
                with patch.object(jobs,'work',side_effect=collector),patch('catalog_pipeline.artifact_restore.restore_completed_result',return_value=False):
                    artifact_jobs.work(56,'google_play',0,120)
                artifact_jobs.unpack('result.enc','decoded','results/56/google_play/0',{'manifest.json','commands.jsonl'})
                meta=json.loads(Path('decoded/manifest.json').read_text())
                self.assertEqual(meta['state'],'collected')
                command=json.loads(Path('decoded/commands.jsonl').read_text())
                self.assertIs(command['request']['records']['com.test.game']['is_free'],False)
                self.assertEqual(command['request']['records']['com.test.game']['play']['rating_count'],0)
                shutil.copyfile('checkpoint.enc','resume.enc')
                os.environ['GITHUB_RUN_ATTEMPT']='2'
                with patch.object(jobs,'work',side_effect=collector),patch('catalog_pipeline.artifact_restore.restore_completed_result',return_value=False):
                    artifact_jobs.work(56,'google_play',0,120)
                self.assertEqual(fetched,[60])
                published=Path('result.enc').read_bytes()
                Path('checkpoint.enc').unlink();Path('resume.enc').unlink()
                os.environ['GITHUB_RUN_ATTEMPT']='3'
                def restore_result(*args):
                    Path('result.enc').write_bytes(published)
                    return True
                with patch('catalog_pipeline.artifact_restore.restore_completed_result',side_effect=restore_result), \
                     patch.object(jobs,'work',side_effect=AssertionError('Published result must not recollect')):
                    artifact_jobs.work(56,'google_play',0,120)
                self.assertEqual(Path('result.enc').read_bytes(),published)
                self.assertTrue(Path('result-restored').is_file())
            finally:
                jobs.rpc=original_rpc;os.chdir(old)


if __name__=='__main__':unittest.main()
