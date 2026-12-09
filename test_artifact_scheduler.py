import sys
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import Mock, patch

sys.path.insert(0, str(Path(__file__).parent / 'host'))
import pipeline_artifact_scheduler as scheduler


class DispatchTests(unittest.TestCase):
    def test_repair_api_failure_does_not_reinterpret_cached_payload(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory);stage=root/'56-google_play';stage.mkdir()
            (stage/'repair.json').write_text('{}')
            observed={'id':123,'head_sha':'a'*40,'path':'.github/workflows/catalog-artifact-google_play.yml',
                      'event':'workflow_dispatch','run_attempt':1,'status':'completed','conclusion':'failure'}
            state={'active_cycle':56,'cycle':{'state':'play'},'provider':'google_play',
                   'run':{'run_id':'123','expected_sha':'a'*40,'dispatch_key':'b'*12}}
            github=Mock();github.call.return_value=observed;control=Mock()
            with patch('artifact_repair_control.verified_repair',side_effect=RuntimeError('GitHub HTTP 502')),patch.object(scheduler,'consume') as consume:
                result=scheduler.active_step(root,control,github,'main',state)
            self.assertEqual(result['state'],'awaiting_repair_verification')
            consume.assert_not_called()
            self.assertEqual([c.args[0]['action'] for c in control.call_args_list],['observe'])

    def test_artifact_download_uses_api_media_type_and_strips_redirect_credentials(self):
        import io
        from urllib.error import HTTPError
        from email.message import Message
        with tempfile.TemporaryDirectory() as directory:
            headers=Message();headers['Location']='https://storage.example/result.zip'
            redirect=HTTPError('https://api.github.com/example',302,'Found',headers,None)
            opener=Mock();opener.open.side_effect=[redirect,io.BytesIO(b'zip-fixture')]
            with patch.object(scheduler,'build_opener',return_value=opener):
                target=Path(directory)/'artifact.zip'
                scheduler.ArtifactGitHub('private-token','example/repo').download('/actions/artifacts/123/zip',target)
            initial=opener.open.call_args_list[0].args[0]
            redirected=opener.open.call_args_list[1].args[0]
            self.assertEqual(initial.get_header('Accept'),'application/vnd.github+json')
            self.assertEqual(initial.get_header('X-github-api-version'),'2022-11-28')
            self.assertIsNone(redirected.get_header('Authorization'))
            self.assertEqual(target.read_bytes(),b'zip-fixture')

    def test_cleanup_failure_does_not_block_active_indexing(self):
        with tempfile.TemporaryDirectory() as directory:
            control=Mock(side_effect=[{'paused':0,'active_cycle':56,'cycle':{'state':'index'}},
                                     {'state':'indexing'}])
            with patch.object(scheduler,'cleanup_retired',side_effect=OSError('DELETE temporarily failed')):
                reply=scheduler.step(Path(directory),control,Mock())
            self.assertEqual(reply['state'],'indexing')
            self.assertIn('DELETE temporarily failed',reply['cleanup_error'])
            self.assertEqual(control.call_args.args[0]['action'],'index')

    def test_failed_release_upload_replaces_only_starter_asset(self):
        for remote_state in ('starter','uploaded'):
            with self.subTest(remote_state=remote_state),tempfile.TemporaryDirectory() as directory:
                root=Path(directory);stage=root/'56-steam'
                inputs=stage/'inputs';inputs.mkdir(parents=True)
                source=inputs/'known.jsonl';source.write_text('"123"\n')
                (stage/'input-manifest.json').write_text(json.dumps({'files':{'known.jsonl':scheduler.digest(source)}}))
                encrypted=stage/'encrypted';encrypted.mkdir();(encrypted/'known.enc').write_bytes(b'encrypted')
                github=Mock()
                def response(method,path,*args):
                    if path=='/releases/tags/catalog-input-56-steam':return {'id':100}
                    if path=='/commits/catalog-input-56-steam':return {'sha':'a'*40}
                    if path=='/releases/100/assets?per_page=100':
                        return [{'name':'known.enc','id':101,'state':remote_state,'size':0}]
                    if method=='DELETE':return {}
                    raise AssertionError((method,path))
                github.call.side_effect=response
                if remote_state=='starter':
                    scheduler.publish_inputs(root,56,'steam','a'*40,Mock(),github)
                    github.upload.assert_called_once_with(100,encrypted/'known.enc')
                    self.assertIn(('DELETE','/releases/assets/101'),[call.args for call in github.call.call_args_list])
                else:
                    with self.assertRaisesRegex(RuntimeError,'immutable snapshot'):
                        scheduler.publish_inputs(root,56,'steam','a'*40,Mock(),github)
                    github.upload.assert_not_called()
                    self.assertFalse(any(call.args[0]=='DELETE' for call in github.call.call_args_list))

    def cached_fixture(self, root, provider='google_play'):
        observed={'id':123,'head_sha':'a'*40,'run_attempt':1}
        folder=root/f'56-{provider}';plan_dir=folder/'plan';plan_dir.mkdir(parents=True)
        plan={'cycle':56,'provider':provider,'workers':60,'delivery':'artifact-v1',
              'github':{'run_id':'123','sha':'a'*40,'attempt':1},'discovery':{'pages':0}}
        (plan_dir/'pipeline-plan.json').write_text(json.dumps(plan))
        payload=folder/'queue'/'0'/'payload';payload.mkdir(parents=True)
        (payload/'commands.jsonl').write_text('')
        metadata={'cycle':56,'provider':provider,'slot':0,'state':'collected',
                  'plan_sha256':scheduler.digest(plan_dir/'pipeline-plan.json'),
                  'input_sha256':'b'*64,'sha256':scheduler.digest(payload/'commands.jsonl'),
                  'commands':0,'github':plan['github']}
        (payload/'manifest.json').write_text(json.dumps(metadata))
        def controller(request,**kwargs):
            if request['action']=='slots':return {'slots':[{'slot':0,'state':'applying','input_hash':'b'*64}]}
            if request['action']=='import':return {'state':'done'}
            return {'state':'pending'}
        return observed,payload,Mock(side_effect=controller)

    def test_cached_plan_and_result_survive_expired_remote_artifacts(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory);observed,payload,control=self.cached_fixture(root)
            github=Mock();github.artifacts.return_value=[]
            reply=scheduler.consume(root,56,'google_play',observed,control,github)
            self.assertEqual(reply['newly_applied'],[0])
            self.assertFalse(payload.exists())
            github.download.assert_not_called()
            imports=[call.args[0] for call in control.call_args_list if call.args[0]['action']=='import']
            self.assertEqual(len(imports),1)

    def test_cached_result_still_checks_provenance(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory);observed,payload,control=self.cached_fixture(root)
            metadata=json.loads((payload/'manifest.json').read_text());metadata['github']['run_id']='999'
            (payload/'manifest.json').write_text(json.dumps(metadata))
            github=Mock();github.artifacts.return_value=[]
            with self.assertRaisesRegex(RuntimeError,'provenance'):
                scheduler.consume(root,56,'google_play',observed,control,github)
            self.assertFalse(any(call.args[0]['action']=='import' for call in control.call_args_list))

    def test_partial_cached_payload_never_imports(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory);observed,payload,control=self.cached_fixture(root)
            (payload/'commands.jsonl').unlink()
            github=Mock();github.artifacts.return_value=[]
            with self.assertRaisesRegex(RuntimeError,'Incomplete cached result'):
                scheduler.consume(root,56,'google_play',observed,control,github)
            self.assertFalse(any(call.args[0]['action']=='import' for call in control.call_args_list))

    def test_partial_steam_plan_never_registers(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory);observed,payload,control=self.cached_fixture(root,'steam')
            github=Mock();github.artifacts.return_value=[]
            with self.assertRaisesRegex(RuntimeError,'Incomplete cached plan'):
                scheduler.consume(root,56,'steam',observed,control,github)
            control.assert_not_called()

    def test_import_failure_does_not_suppress_failed_worker_retry(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory)
            observed={'id':123,'head_sha':'a'*40,'run_attempt':1,'status':'completed','conclusion':'failure',
                      'path':'.github/workflows/catalog-artifact-google_play.yml','event':'workflow_dispatch'}
            state={'paused':0,'active_cycle':56,'cycle':{'state':'play'},'provider':'google_play',
                   'run':{'run_id':'123','expected_sha':'a'*40,'dispatch_key':'key'}}
            control=Mock(return_value=state);github=Mock();github.call.return_value=observed
            with patch.object(scheduler,'consume',side_effect=RuntimeError('Broken artifact https://storage/x?secret=123')):
                reply=scheduler.step(root,control,github)
            self.assertEqual(reply['retry_state'],'retrying_failed_jobs')
            self.assertEqual(reply['state'],'import_error')
            self.assertNotIn('secret',reply['import_error'])
            self.assertTrue(any(call.args[0]=='POST' for call in github.call.call_args_list))
            self.assertFalse(any(call.args[0]['action']=='advance' for call in control.call_args_list))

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
            owner={'run_id':'456','sha':'a'*40,'path':'.github/workflows/catalog-artifact-google_play.yml'}
            control=Mock(side_effect=lambda request,**kw:{'retired':request['provider']=='google_play','runs':[owner]})
            github=Mock();github.artifacts.return_value=[]
            github.call.return_value={'id':456,'head_sha':owner['sha'],'path':owner['path'],'event':'workflow_dispatch','status':'completed'}
            scheduler.cleanup_retired(root,control,github)
            self.assertFalse((root/'56-google_play').exists())
            self.assertTrue((root/'56-steam').exists())
            self.assertEqual(github.call.call_count,3)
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
