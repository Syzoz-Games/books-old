import sys
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import Mock, patch

sys.path.insert(0, str(Path(__file__).parent / 'host'))
import pipeline_artifact_scheduler as scheduler


class DispatchTests(unittest.TestCase):
    def test_lost_retry_response_does_not_immediately_duplicate_request(self):
        with tempfile.TemporaryDirectory() as directory:
            observed={'id':123,'run_attempt':1}
            github=Mock();github.call.side_effect=OSError('Response lost')
            with self.assertRaises(OSError):scheduler.retry_failed(directory,observed,github,1000)
            reply=scheduler.retry_failed(directory,observed,github,1060)
            self.assertEqual(reply['retry_state'],'awaiting_retry_acknowledgement')
            self.assertEqual(github.call.call_count,1)
            github.call.side_effect=None
            self.assertEqual(scheduler.retry_failed(directory,observed,github,1121)['retry_state'],'retrying_failed_jobs')

    def test_retry_rejection_rechecks_concurrent_attempt(self):
        with tempfile.TemporaryDirectory() as directory:
            observed={'id':123,'run_attempt':1,'head_sha':'a'*40,'path':'workflow.yml','event':'workflow_dispatch'}
            github=Mock();github.call.side_effect=[scheduler.GitHubRejected('Conflict',422),
                {**observed,'run_attempt':2,'status':'queued'}]
            self.assertEqual(scheduler.retry_failed(directory,observed,github,1000)['retry_state'],
                             'awaiting_retry_acknowledgement')

    def test_new_failed_attempt_is_not_suppressed_by_previous_retry(self):
        with tempfile.TemporaryDirectory() as directory:
            github=Mock()
            scheduler.retry_failed(directory,{'id':123,'run_attempt':1},github,1000)
            scheduler.retry_failed(directory,{'id':123,'run_attempt':2},github,1010)
            self.assertEqual(github.call.call_count,2)

    def test_cleanup_keeps_active_input_and_removes_only_retired_provider(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory)
            for provider in ('google_play','steam'):
                stage=root/f'56-{provider}';stage.mkdir()
                (stage/'release.json').write_text(json.dumps({'id':123,'tag':f'catalog-input-56-{provider}'}))
            control=Mock(side_effect=lambda request,**kw:{'retired':request['provider']=='google_play'})
            github=Mock()
            scheduler.cleanup_retired(root,control,github)
            self.assertFalse((root/'56-google_play').exists())
            self.assertTrue((root/'56-steam').exists())
            self.assertEqual(github.call.call_count,2)
            self.assertEqual(github.call.call_args.args,('DELETE','/git/refs/tags/catalog-input-56-google_play'))

    def test_interrupted_extraction_is_not_published_and_can_retry(self):
        with tempfile.TemporaryDirectory() as directory:
            destination=Path(directory)/'payload'
            def interrupted(target):
                (target/'manifest.json').write_text('{}')
                raise OSError('Interrupted download')
            with self.assertRaises(OSError):
                scheduler.publish_directory(destination,interrupted,{'manifest.json','commands.jsonl'})
            self.assertFalse(destination.exists())
            def complete(target):
                (target/'manifest.json').write_text('{}')
                (target/'commands.jsonl').write_text('result\n')
            scheduler.publish_directory(destination,complete,{'manifest.json','commands.jsonl'})
            self.assertEqual((destination/'commands.jsonl').read_text(),'result\n')

    def test_missing_result_file_cannot_publish_manifest(self):
        with tempfile.TemporaryDirectory() as directory:
            destination=Path(directory)/'payload'
            with self.assertRaisesRegex(RuntimeError,'missing required'):
                scheduler.publish_directory(destination,lambda p:(p/'manifest.json').write_text('{}'),
                                            {'manifest.json','commands.jsonl'})
            self.assertFalse(destination.exists())

    def test_dispatch_uses_snapshot_tag_not_moving_branch(self):
        with tempfile.TemporaryDirectory() as directory:
            control = Mock(side_effect=[{'paused': 0, 'active_cycle': 56,
                'cycle': {'state': 'google_play'}, 'provider': 'google_play', 'run': None}, {}])
            github = Mock()
            github.call.return_value = {'sha': 'a' * 40}
            with patch.object(scheduler, 'publish_inputs', return_value='catalog-input-56-google_play'):
                result = scheduler.step(Path(directory), control, github)
            self.assertEqual(result['state'], 'dispatched')
            self.assertEqual(github.call.call_args.args[2]['ref'], 'catalog-input-56-google_play')

    def test_recovered_dispatch_uses_same_snapshot_tag(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            ticket = 'b' * 64
            scheduler.DispatchOutbox(root / 'dispatch-private.json').save({
                'cycle': 56, 'provider': 'steam', 'sha': 'a' * 40, 'ticket': ticket,
                'attempted_at': 1, 'input_tag': 'catalog-input-56-steam'})
            control = Mock(return_value={'paused': 0, 'active_cycle': 56,
                'cycle': {'state': 'steam'}, 'provider': 'steam', 'run': {
                    'run_id': None, 'expected_sha': 'a' * 40,
                    'dispatch_key': scheduler.dispatch_key(ticket)}})
            github = Mock()
            github.call.return_value = {'workflow_runs': []}
            scheduler.step(root, control, github)
            self.assertEqual(github.call.call_args.args[2]['ref'], 'catalog-input-56-steam')


if __name__ == '__main__':
    unittest.main()
