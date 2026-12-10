import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import call, patch

from catalog_pipeline import artifact_repair as repair


class RepairRunnerTests(unittest.TestCase):
    def setUp(self):
        self.original = Path.cwd()
        self.directory = tempfile.TemporaryDirectory()
        os.chdir(self.directory.name)
        self.environment = patch.dict(os.environ, {
            'GITHUB_REPOSITORY': 'owner/repo', 'GITHUB_RUN_ID': '456',
            'GITHUB_SHA': 'b'*40, 'GITHUB_RUN_ATTEMPT': '1',
            'GITHUB_ENV': str(Path('github-env').resolve()),
            'CATALOG_REPAIR_ORIGIN_FILE': str(Path('repair-origin.json').resolve())})
        self.environment.start()
        self.origin = {'id': 123, 'head_sha': 'a'*40, 'run_attempt': 3,
                       'event': 'workflow_dispatch', 'status': 'completed', 'conclusion': 'failure',
                       'path': '.github/workflows/catalog-artifact-steam.yml'}

    def tearDown(self):
        self.environment.stop()
        os.chdir(self.original)
        self.directory.cleanup()

    def api_response(self, run=None):
        return subprocess.CompletedProcess('gh', 0, json.dumps(self.origin if run is None else run).encode())

    def test_wrong_origin_rejected_before_plan_or_checkpoint_restore(self):
        changes = [{'id': 999}, {'head_sha': 'c'*40}, {'event': 'push'},
                   {'status': 'in_progress'}, {'conclusion': 'success'},
                   {'path': '.github/workflows/catalog-artifact-google_play.yml'}, {'run_attempt': 0}]
        for change in changes:
            with self.subTest(change=change), \
                 patch.object(repair.subprocess, 'run', return_value=self.api_response({**self.origin, **change})), \
                 patch.object(repair, 'restore_plan') as plan, patch.object(repair, 'list_artifacts') as listing:
                with self.assertRaisesRegex(ValueError, 'expected failed catalog run'):
                    repair.setup(56, 'steam', '123', 'a'*40, 19)
                plan.assert_not_called();listing.assert_not_called()

    def test_original_newest_checkpoint_restored_without_changing_executing_identity(self):
        artifacts = [{'id': 11, 'name': 'catalog-checkpoint-56-steam-19-attempt-1'},
                     {'id': 13, 'name': 'catalog-checkpoint-56-steam-19-attempt-3'}]
        with patch.object(repair.subprocess, 'run', return_value=self.api_response()), \
             patch.object(repair, 'restore_plan', return_value=True) as plan, \
             patch.object(repair, 'list_artifacts', return_value=('owner/repo', artifacts)) as listing, \
             patch.object(repair, 'download_artifact') as download:
            repair.setup(56, 'steam', '123', 'a'*40, 19)
        listing.assert_called_once_with('123')
        download.assert_called_once_with('owner/repo', 13, 'resume.enc', 'checkpoint.enc')
        plan.assert_called_once_with(56, 'steam', origin={'run_id': '123', 'sha': 'a'*40, 'attempt': 3})
        self.assertEqual(os.environ['GITHUB_RUN_ID'], '456')
        self.assertEqual(os.environ['GITHUB_SHA'], 'b'*40)
        self.assertEqual(repair.read_origin(56, 'steam')['github']['run_id'], '123')
        self.assertIn('CATALOG_REPAIR_ORIGIN_FILE=', Path('github-env').read_text())

    def test_repair_retry_prefers_own_checkpoint_over_older_origin(self):
        with patch.dict(os.environ, {'GITHUB_RUN_ATTEMPT': '2'}), \
             patch.object(repair.subprocess, 'run', return_value=self.api_response()), \
             patch.object(repair, 'restore_plan', return_value=True), \
             patch.object(repair, 'list_artifacts', return_value=('owner/repo', [
                 {'id': 99, 'name': 'catalog-checkpoint-56-steam-19-attempt-1'}])) as listing, \
             patch('catalog_pipeline.artifact_restore.restore') as restore, \
             patch.object(repair, 'download_artifact') as download:
            repair.setup(56, 'steam', '123', 'a'*40, 19)
        listing.assert_called_once_with()
        restore.assert_called_once_with(56, 'steam', 19)
        download.assert_not_called()

    def test_explicit_prior_repair_resumes_checkpoint_and_rejects_wrong_cycle(self):
        prior={'id':789,'event':'workflow_dispatch','status':'completed','path':'.github/workflows/catalog-artifact-repair.yml','display_title':'Catalog repair · cycle 56 · steam · origin 123'}
        for valid in (True,False):
            row=prior if valid else {**prior,'display_title':'Catalog repair · cycle 57 · steam · origin 123'}
            with patch.dict(os.environ,REPAIR_CHECKPOINT_RUN='789'),patch.object(repair.subprocess,'run',side_effect=[self.api_response(),self.api_response(row)]),patch.object(repair,'restore_plan',return_value=True),patch.object(repair,'list_artifacts',return_value=('owner/repo',[{'id':99,'name':'catalog-checkpoint-56-steam-19-attempt-2'}])),patch.object(repair,'download_artifact') as download:
                if valid:
                    repair.setup(56,'steam','123','a'*40,19)
                    download.assert_called_once_with('owner/repo',99,'resume.enc','checkpoint.enc')
                else:
                    with self.assertRaisesRegex(ValueError,'does not match'):repair.setup(56,'steam','123','a'*40,19)
                    download.assert_not_called()

    def test_published_original_slot_cannot_be_recollected(self):
        with patch.object(repair.subprocess, 'run', return_value=self.api_response()), \
             patch.object(repair, 'restore_plan', return_value=True), \
             patch.object(repair, 'list_artifacts', return_value=('owner/repo', [
                 {'id': 99, 'name': 'catalog-result-56-steam-19'}])), \
             patch.object(repair, 'download_artifact') as download:
            with self.assertRaisesRegex(RuntimeError, 'Origin already published'):
                repair.setup(56, 'steam', '123', 'a'*40, 19)
            download.assert_not_called()

    def test_ranking_merge_uses_repair_only_for_selected_slots(self):
        selected = [19, 34, 52]
        old = [{'id': 1000+s, 'name': f'catalog-ranking-part-56-steam-{s}'} for s in range(60)]
        new = [{'id': 2000+s, 'name': f'catalog-ranking-part-56-steam-{s}'} for s in selected]
        with patch.object(repair, 'read_origin', return_value={'github': {'run_id': '123'}}), \
             patch.object(repair, 'list_artifacts', side_effect=[('owner/repo', old), ('owner/repo', new)]) as listing, \
             patch.object(repair, 'download_artifact') as download:
            repair.ranking_parts(56, selected)
        self.assertEqual(listing.call_args_list, [call('123'), call()])
        self.assertEqual(download.call_count, 60)
        for slot, arguments in enumerate(download.call_args_list):
            self.assertEqual(arguments, call('owner/repo', (2000 if slot in selected else 1000)+slot,
                                             Path('results')/str(slot)/'ranking.enc', 'ranking.enc'))

    def test_missing_repair_partition_cannot_fall_back_to_original(self):
        old = [{'id': 1000+s, 'name': f'catalog-ranking-part-56-steam-{s}'} for s in range(60)]
        with patch.object(repair, 'read_origin', return_value={'github': {'run_id': '123'}}), \
             patch.object(repair, 'list_artifacts', side_effect=[('owner/repo', old), ('owner/repo', [])]), \
             patch.object(repair, 'download_artifact'):
            with self.assertRaisesRegex(RuntimeError, 'Missing immutable ranking partition 0'):
                repair.ranking_parts(56, [0])


if __name__ == '__main__':
    unittest.main()
