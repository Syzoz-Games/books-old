import unittest
import tempfile
from pathlib import Path
from host.pipeline_scheduler import step, GitHubRejected, DispatchOutbox, dispatch_key

SHA = 'a'*40
class SchedulerTests(unittest.TestCase):
    def setUp(self):
        self.state = {'paused': '0', 'active_cycle': 7, 'cycle': {'state': 'play'},
                      'provider': 'google_play', 'progress': {'ready': True}, 'run': None}
        self.calls = []
    def control(self, req):
        self.calls.append(req)
        if req['action'] == 'status': return self.state
        if req['action'] == 'attach-run': return {'attached': True}
        if req['action'] == 'dispatch-ticket': return {'ticket': req['ticket'], 'dispatch_key': dispatch_key(req['ticket'])}
        return {'state': req['action']}
    def bound(self):
        self.state['run'] = {'run_id': '99', 'run_attempt': 1, 'expected_sha': SHA,
                             'dispatch_key': 'abc', 'dispatched_at': 100}
    def observed(self, **patch):
        return dict({'id':99, 'head_sha': SHA, 'path': '.github/workflows/catalog-google-play.yml',
                     'event': 'workflow_dispatch', 'status': 'completed', 'conclusion': 'success',
                     'run_attempt': 1, 'updated_at': '1970-01-01T00:01:40Z'}, **patch)
    def test_steam_failure_retries_only_failed_jobs(self):
        self.bound();self.state['provider']='steam';calls=[]
        def github(method,path,data=None):
            calls.append((method,path,data))
            if path.startswith('/commits/'):return {'sha':SHA}
            if method=='GET':return self.observed(path='.github/workflows/catalog-steam.yml',conclusion='failure')
            return {}
        result=step(self.control,github,now=500)
        self.assertEqual(result['state'],'retrying_failed_jobs')
        self.assertEqual(calls[-1],('POST','/actions/runs/99/rerun-failed-jobs',{}))
        self.assertEqual(len(self.calls),1)

    def test_paused_does_nothing(self):
        self.state['paused'] = '1'
        self.assertEqual(step(self.control, None)['state'], 'paused')
    def test_rejected_rerun_resumes_in_replacement_without_reset(self):
        for provider in ('google_play','steam'):
            with self.subTest(provider=provider):
                self.setUp();self.bound();self.state['provider']=provider;calls=[]
                def github(method,path,data=None):
                    calls.append((method,path,data))
                    if path.endswith('/rerun-failed-jobs'):raise GitHubRejected('not rerunnable',422)
                    if path.startswith('/commits/'):return {'sha':SHA}
                    if method=='GET':return self.observed(path='.github/workflows/catalog-'+('google-play' if provider=='google_play' else 'steam')+'.yml',conclusion='failure')
                    return {}
                self.assertEqual(step(self.control,github,now=500)['state'],'dispatched')
                self.assertNotIn('start',[r['action'] for r in self.calls])
                self.assertEqual(calls[-1][2]['inputs']['cycle'],'7')

    def test_rejected_rerun_does_not_replace_concurrent_manual_retry(self):
        self.bound();reads=0
        def github(method,path,data=None):
            nonlocal reads
            if path.endswith('/rerun-failed-jobs'):raise GitHubRejected('already running',422)
            if path.startswith('/commits/'):return {'sha':SHA}
            reads+=1
            return self.observed(conclusion='failure') if reads==1 else self.observed(status='in_progress',run_attempt=2)
        self.assertEqual(step(self.control,github,now=500)['state'],'awaiting_run_attempt')
        self.assertEqual([r['action'] for r in self.calls],['status'])

    def test_retry_permission_errors_never_dispatch_replacement(self):
        for code in (401,403,429):
            self.setUp();self.bound()
            def github(method,path,data=None):
                if method=='POST':raise GitHubRejected('rejected',code)
                return {'sha':SHA} if path.startswith('/commits/') else self.observed(conclusion='failure')
            with self.assertRaises(GitHubRejected):step(self.control,github,now=500)
            self.assertEqual([r['action'] for r in self.calls],['status'])
    def test_dispatch_and_private_ticket(self):
        calls=[]
        def github(method,path,data=None):
            calls.append((method,path,data));return {'sha': SHA}
        result=step(self.control, github)
        self.assertEqual(result['state'],'dispatched')
        self.assertNotIn('secret',str(result))
        self.assertEqual(calls[-1][2]['inputs']['dispatch_key'],dispatch_key(calls[-1][2]['inputs']['dispatch_token']))
    def test_definite_rejection_revokes_only_matching_ticket(self):
        def github(method,path,data=None):
            if method=='POST':raise GitHubRejected('403')
            return {'sha':SHA}
        with self.assertRaises(GitHubRejected):step(self.control,github)
        self.assertEqual(self.calls[-1]['action'],'reject-dispatch')
        self.assertEqual(len(self.calls[-1]['dispatch_key']),12)
    def test_ambiguous_dispatch_never_revokes(self):
        def github(method,path,data=None):
            if method=='POST':raise TimeoutError()
            return {'sha':SHA}
        with self.assertRaises(TimeoutError):step(self.control,github)
        self.assertNotIn('reject-dispatch',[r['action'] for r in self.calls])
    def test_recover_exact_run(self):
        self.bound();self.state['run']['run_id']=None
        def github(*args):return {'workflow_runs':[{'id':99,'head_sha':SHA,'display_title':'Play · abc','path':'.github/workflows/catalog-google-play.yml','event':'workflow_dispatch'}]}
        self.assertEqual(step(self.control,github)['state'],'observing')
        self.assertEqual(self.calls[-1]['run_id'],'99')
    def test_missing_run_never_redispatches(self):
        self.bound();self.state['run']['run_id']=None
        self.assertEqual(step(self.control,lambda *a:{'workflow_runs':[]})['state'],'awaiting_dispatch_visibility')
        self.assertEqual(len(self.calls),1)
    def test_success_requires_database_completion(self):
        self.bound();self.state['progress']['ready']=False
        self.assertEqual(step(self.control,lambda *a:self.observed(),now=200)['state'],'retry_backoff')
        self.assertNotIn('advance',[r['action'] for r in self.calls])
    def test_success_advances(self):
        self.bound()
        self.assertEqual(step(self.control,lambda *a:self.observed())['state'],'advance')
    def test_provider_only_success_does_not_advance_to_steam(self):
        self.bound()
        result=step(self.control,lambda *a:self.observed(),only_provider='google_play')
        self.assertEqual(result['state'],'provider_complete')
        self.assertEqual([r['action'] for r in self.calls],['status'])
    def test_provider_only_rejects_other_stages_without_dispatch(self):
        for state in ('steam','index'):
            self.state['cycle']['state']=state
            self.state['provider']='steam' if state=='steam' else None
            self.assertEqual(step(self.control,None,only_provider='google_play')['state'],'provider_restricted')
    def test_provider_only_still_recovers_failed_play_run(self):
        self.bound();calls=[]
        def github(method,path,data=None):
            calls.append((method,path,data))
            return self.observed(conclusion='failure') if path.startswith('/actions/runs/') else {'sha':SHA}
        self.assertEqual(step(self.control,github,now=500,only_provider='google_play')['state'],'retrying_failed_jobs')
        self.assertEqual(calls[-1],('POST','/actions/runs/99/rerun-failed-jobs',{}))
    def test_invalid_provider_restriction_fails_closed(self):
        with self.assertRaises(ValueError):step(self.control,None,only_provider='typo')
        self.assertEqual(self.calls,[])
    def test_queued_run_with_ready_receipts_is_not_replaced(self):
        # GitHub can report queued while some matrix jobs are already running.
        self.bound()
        calls=[]
        def github(method,path,data=None):
            calls.append((method,path))
            return self.observed(status='queued',conclusion=None)
        self.assertEqual(step(self.control,github,now=10000)['state'],'running')
        self.assertEqual(len(calls),1)
        self.assertEqual([r['action'] for r in self.calls],['status'])
    def test_failed_run_preserves_cycle_and_retries_after_backoff(self):
        self.bound()
        # Even if remaining workers drained the DB, a failed run cannot advance.
        requests=[]
        def github(method,path,data=None):
            requests.append((method,path,data))
            return self.observed(conclusion='failure') if path.startswith('/actions/runs/') else {'sha':SHA}
        self.assertEqual(step(self.control,github,now=159)['state'],'retry_backoff')
        self.assertEqual(len(requests),1)
        self.assertEqual(step(self.control,github,now=160)['state'],'retrying_failed_jobs')
        self.assertEqual(requests[-1],('POST','/actions/runs/99/rerun-failed-jobs',{}))
        self.assertNotIn('advance',[r['action'] for r in self.calls])
        self.assertNotIn('start',[r['action'] for r in self.calls])
    def test_both_providers_retry_timeouts_without_reset(self):
        for provider,workflow in [('google_play','catalog-google-play.yml'),('steam','catalog-steam.yml')]:
            with self.subTest(provider=provider):
                self.setUp();self.bound();self.state['provider']=provider;requests=[]
                def github(method,path,data=None):
                    requests.append((method,path,data))
                    if path.startswith('/commits/'):return {'sha':SHA}
                    return self.observed(path='.github/workflows/'+workflow,conclusion='timed_out')
                self.assertEqual(step(self.control,github,now=160)['state'],'retrying_failed_jobs')
                self.assertEqual(requests[-1],('POST','/actions/runs/99/rerun-failed-jobs',{}))
                self.assertEqual([r['action'] for r in self.calls],['status'])
    def test_wrong_commit_never_advances_and_waits_for_terminal(self):
        self.bound()
        self.assertEqual(step(self.control,lambda *a:self.observed(head_sha='b'*40,status='in_progress'))['state'],'running')
        self.assertNotIn('advance',[r['action'] for r in self.calls])
    def test_wrong_commit_terminal_run_is_replaced_after_backoff(self):
        self.bound();requests=[]
        def github(method,path,data=None):
            requests.append((method,path))
            return self.observed(head_sha='b'*40) if path.startswith('/actions/runs/') else {'sha':SHA}
        self.assertEqual(step(self.control,github,now=500)['state'],'dispatched')
        self.assertEqual(requests[-1][0],'POST')
    def test_ref_race_is_recovered_by_dispatch_correlation(self):
        self.bound();self.state['run']['run_id']=None
        candidate={**self.observed(head_sha='b'*40),'display_title':'Play · abc'}
        self.assertEqual(step(self.control,lambda *a:{'workflow_runs':[candidate]})['state'],'observing')
    def test_run_attachment_changed_does_not_claim_observing(self):
        self.bound();self.state['run']['run_id']=None
        candidate={**self.observed(),'display_title':'Play · abc'}
        def control(request):
            return {'attached':False} if request['action']=='attach-run' else self.control(request)
        self.assertEqual(step(control,lambda *a:{'workflow_runs':[candidate]})['state'],'run_changed')
    def test_newer_unbound_attempt_cannot_advance(self):
        self.bound()
        self.assertEqual(step(self.control,lambda *a:self.observed(run_attempt=2),now=200)['state'],'retry_backoff')
        self.assertNotIn('advance',[r['action'] for r in self.calls])
    def test_wrong_run_identity_is_rejected(self):
        self.bound()
        with self.assertRaises(RuntimeError):step(self.control,lambda *a:self.observed(id=100))
    def test_advance_carries_exact_polled_identity(self):
        self.bound();step(self.control,lambda *a:self.observed())
        self.assertEqual(self.calls[-1]['observed'],{'run_id':'99','sha':SHA,'attempt':1,'dispatch_key':'abc'})
    def test_busy_start_is_not_reported_started(self):
        self.state['active_cycle']=None
        def control(request):return {'state':'busy','reason':'maintenance'} if request['action']=='start' else self.control(request)
        self.assertEqual(step(control,None)['state'],'busy')

    def test_old_attempt_blocks(self):
        self.bound();self.state['run']['run_attempt']=2
        self.assertEqual(step(self.control,lambda *a:self.observed())['state'],'awaiting_run_attempt')
    def test_private_outbox_survives_crash_before_registration(self):
        with tempfile.TemporaryDirectory() as directory:
            path=Path(directory)/'private.json';box=DispatchOutbox(path)
            def failing_control(request):
                if request['action']=='dispatch-ticket':raise OSError('crash before registration')
                return self.control(request)
            with self.assertRaises(OSError):step(failing_control,lambda *a:{'sha':SHA},now=100,outbox=box)
            saved=DispatchOutbox(path);ticket=saved.record['ticket']
            self.assertEqual(path.stat().st_mode & 0o777,0o600)
            result=step(self.control,lambda *a:{},now=101,outbox=saved)
            self.assertEqual(result['state'],'dispatched')
            self.assertEqual(saved.record['ticket'],ticket)
            self.assertNotIn(ticket,str(result))
    def test_complete_absence_replays_same_ticket_after_grace(self):
        self.bound();self.state['run']['run_id']=None
        ticket='c'*64;self.state['run']['dispatch_key']=dispatch_key(ticket)
        box=DispatchOutbox();box.save({'cycle':7,'provider':'google_play','sha':SHA,'ticket':ticket,'ref':'main','created_at':100,'last_attempt_at':100,'attempts':1})
        posts=[]
        def github(method,path,data=None):
            if method=='POST':posts.append(data);return {}
            return {'workflow_runs':[]}
        result=step(self.control,github,now=401,outbox=box)
        self.assertEqual(result['state'],'redispatched_same_ticket')
        self.assertEqual(posts[0]['inputs']['dispatch_token'],ticket)
        self.assertEqual(box.record['attempts'],2)
    def test_partial_run_listing_never_replays(self):
        self.bound();self.state['run']['run_id']=None
        ticket='c'*64;self.state['run']['dispatch_key']=dispatch_key(ticket)
        box=DispatchOutbox();box.save({'cycle':7,'provider':'google_play','sha':SHA,'ticket':ticket,'ref':'main','created_at':100,'last_attempt_at':100,'attempts':1})
        result=step(self.control,lambda *a:{'workflow_runs':[{'created_at':'1970-01-01T00:02:00Z'}]*100},now=401,outbox=box)
        self.assertEqual(result['state'],'awaiting_dispatch_visibility')
        self.assertEqual(box.record['attempts'],1)
    def test_grace_prevents_dispatch_visibility_duplicates(self):
        self.bound();self.state['run']['run_id']=None
        ticket='c'*64;self.state['run']['dispatch_key']=dispatch_key(ticket)
        box=DispatchOutbox();box.save({'cycle':7,'provider':'google_play','sha':SHA,'ticket':ticket,'ref':'main','created_at':100,'last_attempt_at':100,'attempts':1})
        self.assertEqual(step(self.control,lambda *a:{'workflow_runs':[]},now=200,outbox=box)['state'],'awaiting_dispatch_visibility')
    def test_bound_run_erases_private_pending_ticket(self):
        self.bound();box=DispatchOutbox();box.save({'ticket':'c'*64})
        step(self.control,lambda *a:self.observed(),outbox=box)
        self.assertIsNone(box.record)

    def test_index_is_separate_tick(self):
        self.state['cycle']['state']='index'
        self.assertEqual(step(self.control,None)['state'],'index')
    def test_empty_cycle_starts_without_dispatch(self):
        self.state['active_cycle']=None
        self.assertEqual(step(self.control,None)['state'],'started')

if __name__=='__main__':unittest.main()
