import hashlib
import json
import os
from pathlib import Path
import shutil
import tempfile
import unittest
from unittest.mock import patch

from catalog_pipeline import artifact_jobs, jobs


class ArtifactWorkerTests(unittest.TestCase):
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
                def collector(*args):
                    base={'schema':2,'cycle':56,'provider':'google_play'}
                    claim=jobs.rpc({**base,'action':'claim'},45)
                    if claim['state']=='claimed':
                        fetched.append(claim['batch'])
                        receipt=jobs.rpc({**base,'action':'submit','batch':60,'lease_token':'b'*64,
                                          'records':{'com.test.game':{'play':{'rating_count':0},'is_free':False}}},45)
                        self.assertEqual(receipt['state'],'staged')
                    return {'state':'complete'}
                with patch.object(jobs,'work',side_effect=collector):
                    artifact_jobs.work(56,'google_play',0,120)
                artifact_jobs.unpack('result.enc','decoded','results/56/google_play/0',{'manifest.json','commands.jsonl'})
                meta=json.loads(Path('decoded/manifest.json').read_text())
                self.assertEqual(meta['state'],'collected')
                command=json.loads(Path('decoded/commands.jsonl').read_text())
                self.assertIs(command['request']['records']['com.test.game']['is_free'],False)
                self.assertEqual(command['request']['records']['com.test.game']['play']['rating_count'],0)
                shutil.copyfile('checkpoint.enc','resume.enc')
                os.environ['GITHUB_RUN_ATTEMPT']='2'
                with patch.object(jobs,'work',side_effect=collector):
                    artifact_jobs.work(56,'google_play',0,120)
                self.assertEqual(fetched,[60])
            finally:
                jobs.rpc=original_rpc;os.chdir(old)


if __name__=='__main__':unittest.main()
