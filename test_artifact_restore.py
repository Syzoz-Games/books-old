import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch
import zipfile

from catalog_pipeline.artifact_restore import restore, select_checkpoint
from catalog_pipeline import artifact_jobs, jobs


class RestoreTests(unittest.TestCase):
    def test_prepare_retry_restores_exact_plan_bytes_without_provider_calls(self):
        original=Path.cwd()
        for provider in ('google_play','steam'):
            with self.subTest(provider=provider),tempfile.TemporaryDirectory() as directory,patch.dict(os.environ,{
                    'GITHUB_REPOSITORY':'owner/repo','GITHUB_RUN_ID':'123','GITHUB_SHA':'a'*40,'GITHUB_RUN_ATTEMPT':'2'}):
                try:
                    os.chdir(directory)
                    plan={'cycle':56,'provider':provider,'workers':60,'delivery':'artifact-v1',
                          'github':{'run_id':'123','sha':'a'*40,'attempt':1},'discovery':{'pages':0}}
                    exact=json.dumps(plan,indent=3).encode()+b'\n'
                    def command(args,**kwargs):
                        if '--slurp' in args:
                            return subprocess.CompletedProcess(args,0,json.dumps([{'artifacts':[
                                {'id':42,'name':f'catalog-plan-56-{provider}','expired':False}]}]).encode())
                        with zipfile.ZipFile(kwargs['stdout'],'w') as archive:
                            archive.writestr('pipeline-plan.json',exact)
                            if provider=='steam':archive.writestr('pipeline-rankings/plan.json',b'{"original": true}\n')
                        return subprocess.CompletedProcess(args,0)
                    with patch('catalog_pipeline.artifact_restore.subprocess.run',side_effect=command), \
                         patch('play_discovery.manifest',side_effect=AssertionError('Must reuse plan')), \
                         patch('catalog_pipeline.steam.query_page',side_effect=AssertionError('Must reuse plan')):
                        artifact_jobs.prepare(56,provider)
                    self.assertEqual(Path('pipeline-plan.json').read_bytes(),exact)
                    self.assertTrue(Path('plan-restored').is_file())
                    if provider=='steam':self.assertEqual(Path('pipeline-rankings/plan.json').read_bytes(),b'{"original": true}\n')
                finally:os.chdir(original)

    def test_prepare_restore_rejects_wrong_run_before_publication(self):
        from catalog_pipeline.artifact_restore import restore_plan
        with tempfile.TemporaryDirectory() as directory,patch.dict(os.environ,{
                'GITHUB_RUN_ID':'123','GITHUB_SHA':'a'*40,'GITHUB_RUN_ATTEMPT':'2'}):
            plan={'cycle':56,'provider':'google_play','workers':60,'delivery':'artifact-v1',
                  'github':{'run_id':'999','sha':'a'*40,'attempt':1}}
            def download(args,**kwargs):
                with zipfile.ZipFile(kwargs['stdout'],'w') as archive:
                    archive.writestr('pipeline-plan.json',json.dumps(plan))
                return subprocess.CompletedProcess(args,0)
            with patch('catalog_pipeline.artifact_restore.list_artifacts',return_value=('owner/repo',[
                    {'id':42,'name':'catalog-plan-56-google_play','expired':False}])), \
                 patch('catalog_pipeline.artifact_restore.subprocess.run',side_effect=download):
                with self.assertRaisesRegex(ValueError,'provenance'):
                    restore_plan(56,'google_play',directory)
            self.assertFalse((Path(directory)/'pipeline-plan.json').exists())

    def test_ranking_retry_reuses_published_bytes_without_recollecting(self):
        original=Path.cwd()
        with tempfile.TemporaryDirectory() as directory, patch.dict(os.environ, {
                'STEAM_SYNC_TOKEN':'test-encryption-secret-'*3,'GITHUB_RUN_ID':'123',
                'GITHUB_SHA':'a'*40,'GITHUB_RUN_ATTEMPT':'2'}):
            try:
                os.chdir(directory)
                plan={'cycle':56,'provider':'steam','workers':60,'delivery':'artifact-v1',
                      'github':{'run_id':'123','sha':'a'*40,'attempt':1}}
                Path('pipeline-plan.json').write_text(json.dumps(plan))
                Path('commands.jsonl').write_text('original commands\n')
                metadata={'cycle':56,'provider':'steam','slot':60,'state':'collected',
                          'plan_sha256':artifact_jobs.digest('pipeline-plan.json'),
                          'sha256':artifact_jobs.digest('commands.jsonl'),
                          'github':{'run_id':'123','sha':'a'*40,'attempt':1}}
                Path('manifest.json').write_text(json.dumps(metadata))
                artifact_jobs.pack({'manifest.json':Path('manifest.json'),'commands.jsonl':Path('commands.jsonl')},
                                   'result.enc','results/56/steam/60')
                before=Path('result.enc').read_bytes()
                with patch.object(jobs,'read_plan',return_value=plan), \
                     patch('catalog_pipeline.artifact_restore.restore_ranking_result',return_value=True), \
                     patch('steam_rankings.assemble',side_effect=AssertionError('Must not recollect')):
                    artifact_jobs.rankings(56)
                self.assertEqual(Path('result.enc').read_bytes(),before)
                self.assertTrue(Path('result-restored').is_file())
            finally:os.chdir(original)

    def test_versioned_checkpoint_selects_newest_without_deleting_previous(self):
        artifacts=[{'id':10,'name':'catalog-checkpoint-56-steam-3-attempt-1'},
                   {'id':20,'name':'catalog-checkpoint-56-steam-3-attempt-2'}]
        self.assertEqual(select_checkpoint(artifacts,56,'steam',3),20)
        self.assertEqual(select_checkpoint(artifacts[:1],56,'steam',3),10)

    def test_published_result_bypasses_checkpoint_loss_but_is_not_recollected(self):
        with patch('catalog_pipeline.artifact_restore.list_artifacts',return_value=('owner/repo',[
                {'id':42,'name':'catalog-result-56-steam-3'}])), \
             patch('catalog_pipeline.artifact_restore.select_checkpoint',side_effect=AssertionError('No recollection')):
            self.assertFalse(restore(56,'steam',3))

    def test_absent_checkpoint_is_distinct_from_published_result(self):
        self.assertIsNone(select_checkpoint([], 56, 'steam', 3))
        with self.assertRaisesRegex(RuntimeError, 'Published result'):
            select_checkpoint([{'id': 1, 'name': 'catalog-result-56-steam-3'}], 56, 'steam', 3)

    def test_expired_checkpoint_is_not_silently_discarded(self):
        with self.assertRaisesRegex(RuntimeError, 'expired'):
            select_checkpoint([{'id': 1, 'name': 'catalog-checkpoint-56-steam-3', 'expired': True}], 56, 'steam', 3)

    def test_listing_error_never_allows_fresh_collection(self):
        with patch.dict(os.environ, {'GITHUB_REPOSITORY': 'owner/repo', 'GITHUB_RUN_ID': '123'}), \
             patch('catalog_pipeline.artifact_restore.subprocess.run', side_effect=subprocess.CalledProcessError(1, 'gh')):
            with self.assertRaises(subprocess.CalledProcessError):
                restore(56, 'steam', 3)

    def test_restore_downloads_exact_artifact_and_publishes_only_complete_archive(self):
        with tempfile.TemporaryDirectory() as directory, patch.dict(os.environ, {
                'GITHUB_REPOSITORY': 'owner/repo', 'GITHUB_RUN_ID': '123'}):
            destination = Path(directory)/'resume.enc'
            def command(args, **kwargs):
                if '--slurp' in args:
                    return subprocess.CompletedProcess(args, 0, json.dumps([{'artifacts': [
                        {'id': 42, 'name': 'catalog-checkpoint-56-steam-3', 'expired': False}]}]).encode())
                self.assertEqual(args[-1], '/repos/owner/repo/actions/artifacts/42/zip')
                with zipfile.ZipFile(kwargs['stdout'], 'w') as archive:
                    archive.writestr('checkpoint.enc', b'encrypted-state')
                return subprocess.CompletedProcess(args, 0)
            with patch('catalog_pipeline.artifact_restore.subprocess.run', side_effect=command):
                self.assertTrue(restore(56, 'steam', 3, destination))
            self.assertEqual(destination.read_bytes(), b'encrypted-state')

    def test_failed_download_does_not_replace_checkpoint(self):
        with tempfile.TemporaryDirectory() as directory, patch.dict(os.environ, {
                'GITHUB_REPOSITORY': 'owner/repo', 'GITHUB_RUN_ID': '123'}):
            destination = Path(directory)/'resume.enc';destination.write_bytes(b'original')
            listing = subprocess.CompletedProcess('gh', 0, json.dumps([{'artifacts': [
                {'id': 42, 'name': 'catalog-checkpoint-56-steam-3', 'expired': False}]}]).encode())
            with patch('catalog_pipeline.artifact_restore.subprocess.run', side_effect=[listing, subprocess.CalledProcessError(1, 'gh')]):
                with self.assertRaises(subprocess.CalledProcessError):restore(56, 'steam', 3, destination)
            self.assertEqual(destination.read_bytes(), b'original')

    def test_workflows_publish_checkpoint_before_result(self):
        for provider in ('steam', 'google_play'):
            workflow = (Path(__file__).parent/'.github/workflows'/f'catalog-artifact-{provider}.yml').read_text()
            self.assertIn("hashFiles('plan-restored')",workflow)
            workflow=(Path(__file__).parent/'.github/actions/catalog-partition/action.yml').read_text()
            self.assertLess(workflow.index('name: Preserve resumable collection journal'), workflow.index('name: Deliver result immediately'))
            restore_step = workflow.split('name: Restore prior local collection journal when retrying')[1].split('name: Collect assigned games')[0]
            self.assertNotIn('continue-on-error', restore_step)
            checkpoint_step=workflow.split('name: Preserve resumable collection journal')[1].split('    - name:')[0]
            self.assertIn('-attempt-${{ github.run_attempt }}',checkpoint_step)
            self.assertIn('overwrite: false',checkpoint_step)
            self.assertIn("/result-restored",workflow)
            if provider == 'steam':
                self.assertLess(workflow.index('name: Deliver compact ranking partition'), workflow.index('name: Deliver result immediately'))


if __name__ == '__main__':
    unittest.main()
