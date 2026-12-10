import json
import tempfile
from pathlib import Path
import unittest
from unittest.mock import Mock, patch
from catalog_pipeline import jobs
from catalog_pipeline.worker import PendingWork, BudgetExhausted, CheckpointWait, CheckpointUnavailable


class FakeClock:
    def __init__(self, now=100):self.now=float(now)
    def time(self):return self.now
    def sleep(self, seconds):self.now+=seconds


class JobsTests(unittest.TestCase):
    def test_completed_provider_workers_need_no_host_connection(self):
        with patch.object(jobs,'read_plan',return_value={'provider_complete':True}),patch.object(jobs,'bind_run') as bind,patch.object(jobs,'rpc') as rpc:
            self.assertEqual(jobs.work(54,'google_play',32,21000),{'state':'complete','discovery_pages':0,'phases':[]})
        bind.assert_not_called();rpc.assert_not_called()

    def test_finalizer_recovers_leases_then_waits_for_saved_receipts(self):
        clock=FakeClock();worker=Mock()
        leased={'ready':False,'scan_done':True,'discovery_done':True,'batches':{'leased':4}}
        queued={**leased,'batches':{'queued':4}}
        worker.request.side_effect=[{'state':'done'},leased,leased,queued,{'ready':True}]
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={}),patch.object(jobs,'Worker',return_value=worker),patch.object(jobs,'recover_refresh') as recover,patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print') as output:
            jobs.finalize(54,'google_play')
        self.assertEqual(recover.call_count,2)
        self.assertTrue(json.loads(output.call_args.args[0])['ready'])

    def test_recovery_real_worker_reclaims_and_submits_expired_batch(self):
        from catalog_pipeline.worker import Worker
        clock=FakeClock();calls=[]
        def rpc(payload,timeout):
            calls.append(payload)
            if payload['action']=='claim':
                if len([p for p in calls if p['action']=='claim'])>1:return {'state':'drained'}
                return {'state':'claimed','provider':'google_play','cycle':54,'batch':219846,'lease_token':'b'*64,
                        'games':[{'package':'com.example.game'}]}
            return {'state':'committed','cycle':54,'batch':219846,'result':{}}
        def fetch(packages,timeout):
            return {p:{'play':{'package':p,'checked_at':123}} for p in packages},{}
        with patch.object(jobs,'rpc',rpc),patch.object(jobs,'Worker',side_effect=lambda c,r:Worker(c,r,fetch,clock.time,clock.sleep)),patch('time.monotonic',side_effect=clock.time):
            jobs.recover_refresh(54,'google_play',{},1000)
        submit=next(p for p in calls if p['action']=='submit')
        self.assertEqual(submit['batch'],219846)
        self.assertEqual(submit['lease_token'],'b'*64)
        self.assertTrue(submit['async_accept'])

    def test_recovery_retains_worker_after_unacknowledged_submission(self):
        worker=Mock();worker.run.side_effect=[CheckpointUnavailable('lost ack'),{'state':'drained'}]
        clock=FakeClock()
        with patch.object(jobs,'Worker',return_value=worker) as constructor,patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep):
            jobs.recover_refresh(54,'google_play',{},1000)
        self.assertEqual(constructor.call_count,1)
        self.assertEqual(worker.run.call_count,2)

    def test_recovery_does_not_hide_origin_rejection(self):
        worker=Mock();worker.run.side_effect=RuntimeError('HTTP 422')
        with patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',return_value=100):
            with self.assertRaisesRegex(RuntimeError,'422'):
                jobs.recover_refresh(54,'google_play',{},1000)

    def test_startup_recovers_within_five_minutes(self):
        from catalog_pipeline.worker import Worker
        clock=FakeClock();requests=[]
        def rpc(payload, timeout):
            requests.append(payload)
            if clock.time()<250:raise OSError('SSH connection_timeout')
            return {'state':'bound'}
        with patch.object(jobs,'Worker',side_effect=lambda c,r:Worker(c,r,clock=clock.time,sleep=clock.sleep)),patch.object(jobs,'rpc',rpc),patch('time.monotonic',side_effect=clock.time),patch('builtins.print'):
            result=jobs.bind_run(54,'google_play',1000)
        self.assertEqual(result,{'state':'bound'})
        self.assertGreaterEqual(clock.time(),250)
        self.assertLess(clock.time(),1000)
        self.assertTrue(all(p is requests[0] for p in requests))

    def test_startup_persistent_outage_respects_explicit_deadline(self):
        from catalog_pipeline.worker import Worker
        clock=FakeClock()
        with patch.object(jobs,'Worker',side_effect=lambda c,r:Worker(c,r,clock=clock.time,sleep=clock.sleep)),patch.object(jobs,'rpc',side_effect=OSError('connection_timeout')),patch('time.monotonic',side_effect=clock.time),patch('builtins.print'):
            with self.assertRaises(CheckpointUnavailable):jobs.bind_run(54,'google_play',1000)
        self.assertLessEqual(clock.time(),1000)
        self.assertGreaterEqual(clock.time(),999)

    def test_parallel_startup_time_is_deducted_from_work_budget(self):
        clock=FakeClock()
        with patch.dict('os.environ',{'PLAY_REQUEST_PARALLELISM':'50'}),patch.object(jobs,'read_plan',return_value={}),patch.object(jobs,'bind_run',side_effect=lambda *a:clock.sleep(600)) as bind,patch('catalog_pipeline.parallel.run_lanes',return_value={}) as lanes,patch('time.monotonic',side_effect=clock.time):
            jobs.work(54,'google_play',12,21000)
        self.assertEqual(bind.call_args.args[2],21030)
        self.assertEqual(lanes.call_args.args[3],20400)

    def test_startup_recovers_upstream_block_beyond_old_ninety_second_window(self):
        from catalog_pipeline.worker import Worker
        from catalog_pipeline.checkpoint_transport import CheckpointBusy
        clock=FakeClock();requests=[]
        def rpc(payload,timeout):
            requests.append(dict(payload))
            if clock.time()<250:raise CheckpointBusy('Unmarked upstream HTTP 403')
            return {'state':'bound'}
        def worker(cycle,rpc):return Worker(cycle,rpc,clock=clock.time,sleep=clock.sleep)
        with patch.object(jobs,'Worker',side_effect=worker),patch.object(jobs,'rpc',rpc),patch('time.monotonic',side_effect=clock.time):
            jobs.bind_run(50,'google_play')
        self.assertGreaterEqual(clock.time(),250)
        self.assertLess(clock.time(),400)
        self.assertTrue(all(r=={'schema':2,'action':'bind-run','cycle':50,'provider':'google_play'} for r in requests))

    def test_startup_block_is_bounded_and_origin_rejection_still_fails_immediately(self):
        from catalog_pipeline.worker import Worker
        from catalog_pipeline.checkpoint_transport import CheckpointBusy
        for error in (CheckpointBusy('upstream blocked'),RuntimeError('Origin authorization rejected')):
            clock=FakeClock()
            def worker(cycle,rpc):return Worker(cycle,rpc,clock=clock.time,sleep=clock.sleep)
            with patch.object(jobs,'Worker',side_effect=worker),patch.object(jobs,'rpc',side_effect=error),patch('time.monotonic',side_effect=clock.time):
                with self.assertRaises(RuntimeError):jobs.bind_run(50,'google_play')
            if isinstance(error,CheckpointBusy):
                self.assertLessEqual(clock.time(),1300)
                self.assertGreaterEqual(clock.time(),1299)
            else:self.assertEqual(clock.time(),100)

    def test_startup_recovers_after_ten_minute_host_outage(self):
        from catalog_pipeline.worker import Worker
        clock=FakeClock();requests=[]
        def rpc(payload,timeout):
            requests.append(payload)
            if clock.time()<700:raise OSError('host temporarily unreachable')
            return {'state':'bound'}
        with patch.object(jobs,'Worker',side_effect=lambda c,r:Worker(c,r,clock=clock.time,sleep=clock.sleep)),patch.object(jobs,'rpc',rpc),patch('time.monotonic',side_effect=clock.time),patch('builtins.print'):
            self.assertEqual(jobs.bind_run(54,'steam',2000),{'state':'bound'})
        self.assertGreaterEqual(clock.time(),700)
        self.assertLess(clock.time(),1300)
        self.assertTrue(all(p is requests[0] for p in requests))

    def test_finalizer_retries_outage_longer_than_ninety_seconds(self):
        from catalog_pipeline.worker import Worker
        clock=FakeClock();requests=[]
        def rpc(payload,timeout):
            requests.append(payload)
            if clock.time()<400:raise OSError('connection interrupted')
            return {'state':'done'} if payload['action']=='discovery-finish' else {'ready':True}
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={}),patch.object(jobs,'Worker',side_effect=lambda c,r:Worker(c,r,clock=clock.time,sleep=clock.sleep)),patch.object(jobs,'rpc',rpc),patch('time.monotonic',side_effect=clock.time),patch('builtins.print') as output:
            jobs.finalize(54,'google_play')
        self.assertTrue(json.loads(output.call_args.args[0])['ready'])
        replay=[p for p in requests if p['action']=='discovery-finish']
        self.assertGreater(len(replay),1)
        self.assertTrue(all(p is replay[0] for p in replay))

    def test_host_interruptions_keep_retrying_page_past_three_attempts(self):
        clock=FakeClock();discovery=Mock();worker=Mock()
        worker.run.return_value={'state':'drained'}
        def page(*args):
            clock.sleep(20)
            if discovery.run_page.call_count <= 4:
                raise CheckpointUnavailable('checkpoint connection interrupted')
            return {'page':0}
        discovery.run_page.side_effect=page
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':1}}),patch.object(jobs,'PlayDiscovery',return_value=discovery),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            result=jobs.work_lane(1,'google_play',0,900)
        self.assertEqual(discovery.run_page.call_count,5)
        self.assertEqual(result,{'state':'complete','discovery_pages':0,'phases':[]})

    def test_persistent_host_outage_still_fails_at_job_deadline(self):
        clock=FakeClock();discovery=Mock();worker=Mock()
        worker.run.return_value={'state':'drained'}
        def page(*args):
            clock.sleep(80)
            raise CheckpointUnavailable('checkpoint connection interrupted')
        discovery.run_page.side_effect=page
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':1}}),patch.object(jobs,'PlayDiscovery',return_value=discovery),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            with self.assertRaisesRegex(PendingWork,'page:0.*connection interrupted'):
                jobs.work_lane(1,'google_play',0,900)
        self.assertGreater(discovery.run_page.call_count,3)
        self.assertLessEqual(clock.now,1000)

    def test_finalizer_drains_release_work_added_after_workers_finish(self):
        worker=Mock();search=Mock();search.run.return_value={'state':'drained'}
        pending={'ready':False,'scan_done':True,'discovery_done':True,'pending':0,
                 'batches':{'done':26987,'leased':0},'release_search_due':1}
        worker.request.side_effect=[{'state':'done'},pending,{'ready':True}]
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan'),patch.object(jobs,'Worker',return_value=worker),patch('catalog_pipeline.play_release_search.PlayReleaseSearch',return_value=search),patch('builtins.print') as output:
            jobs.finalize(48,'google_play',[{'state':'complete'}]*60)
        self.assertEqual([c.args[0] for c in search.run.call_args_list],list(range(60)))
        self.assertTrue(json.loads(output.call_args.args[0])['ready'])

    def test_finalizer_waits_for_saver_before_draining_late_releases(self):
        clock=FakeClock();worker=Mock();search=Mock();search.run.return_value={'state':'drained'}
        queued={'ready':False,'scan_done':True,'discovery_done':True,'pending':1,
                'batches':{'queued':1},'release_search_due':0}
        drained={**queued,'pending':0,'batches':{'queued':0},'release_search_due':1}
        worker.request.side_effect=[{'state':'done'},queued,drained,{'ready':True}]
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan'),patch.object(jobs,'Worker',return_value=worker),patch('catalog_pipeline.play_release_search.PlayReleaseSearch',return_value=search),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            jobs.finalize(48,'google_play')
        self.assertEqual(clock.now,105)
        self.assertEqual(search.run.call_count,60)

    def test_finalizer_never_marks_remaining_regional_work_ready(self):
        worker=Mock();search=Mock();search.run.return_value={'state':'drained'}
        pending={'ready':False,'scan_done':True,'discovery_done':True,'pending':0,
                 'batches':{},'release_search_due':1}
        worker.request.side_effect=[{'state':'done'},pending,pending]
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan'),patch.object(jobs,'Worker',return_value=worker),patch('catalog_pipeline.play_release_search.PlayReleaseSearch',return_value=search),patch('builtins.print'):
            with self.assertRaisesRegex(PendingWork,'unfinished provider work'):
                jobs.finalize(48,'google_play')

    def test_finalizer_replays_real_regional_worker_for_late_game(self):
        from catalog_pipeline.play_release_search import PlayReleaseSearch
        package='com.marimari90.befcasic';saved=[];slots=[]
        def rpc(payload,timeout):
            action=payload['action']
            if action=='discovery-finish':return {'state':'done'}
            if action=='status':
                return {'ready':bool(saved),'scan_done':True,'discovery_done':True,
                        'pending':0,'batches':{},'release_search_due':0 if saved else 1}
            if action=='release-current':
                slots.append(payload['slot'])
                return {'games':[{'package':package,'listing_revision':'v1'}],'next_region':224} if payload['slot']==11 and not saved else {'games':[]}
            if action=='release-submit':
                saved.append(payload)
                return {'state':'committed'}
            self.fail(action)
        # Exercise the real regional parser/submit control flow; only provider
        # I/O is replaced. An empty last region completes the existing fallback.
        search=PlayReleaseSearch(48,rpc,fetch=lambda packages,region,timeout:{p:{'state':'absent'} for p in packages})
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan'),patch.object(jobs,'rpc',side_effect=rpc),patch('catalog_pipeline.play_release_search.PlayReleaseSearch',return_value=search),patch('catalog_pipeline.play_release_search.fetch_appstorespy_releases',return_value={}),patch('builtins.print') as output:
            jobs.finalize(48,'google_play')
        self.assertEqual(set(slots),set(range(60)))
        self.assertEqual(len(saved),1)
        self.assertEqual(saved[0]['slot'],11)
        self.assertEqual(saved[0]['results'][package]['next_region'],225)
        self.assertNotIn('release_ts',saved[0]['results'][package])
        self.assertTrue(json.loads(output.call_args.args[0])['ready'])

    def test_finalizer_regional_deadline_remains_checkpointed_not_complete(self):
        worker=Mock();search=Mock();search.run.side_effect=BudgetExhausted('regional deadline')
        worker.request.side_effect=[{'state':'done'},{'ready':False,'scan_done':True,
            'discovery_done':True,'pending':0,'batches':{},'release_search_due':1}]
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan'),patch.object(jobs,'Worker',return_value=worker),patch('catalog_pipeline.play_release_search.PlayReleaseSearch',return_value=search):
            with self.assertRaises(BudgetExhausted):jobs.finalize(48,'google_play')

    def test_release_search_uses_existing_lane_zero_only(self):
        plan={'discovery':{'pages':0},'tags':{},'release_search':True}
        worker=Mock();worker.run.return_value={'state':'drained'}
        search=Mock();search.run.return_value={'state':'drained'}
        with patch.object(jobs,'PlayDiscovery'),patch.object(jobs,'Worker',return_value=worker),patch('catalog_pipeline.play_release_search.PlayReleaseSearch',return_value=search) as constructor,patch('builtins.print'):
            for lane in (0,1,49):
                result=jobs.work_lane(1,'google_play',5,900,lane=lane,lanes=50,plan=plan)
                self.assertEqual(result['state'],'complete')
        self.assertEqual(constructor.call_count,1)
        self.assertEqual(search.run.call_count,1)
        self.assertEqual(search.run.call_args.args[0],5)

    def test_release_deadline_stays_checkpointed_not_complete(self):
        plan={'discovery':{'pages':0},'tags':{},'release_search':True}
        clock=FakeClock();worker=Mock();worker.run.return_value={'state':'drained'}
        search=Mock()
        def run(*args):clock.sleep(60);raise BudgetExhausted('bounded region search')
        search.run.side_effect=run
        with patch.object(jobs,'PlayDiscovery'),patch.object(jobs,'Worker',return_value=worker),patch('catalog_pipeline.play_release_search.PlayReleaseSearch',return_value=search),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            result=jobs.work_lane(1,'google_play',5,120,plan=plan)
        self.assertEqual(result,{'state':'checkpointed','discovery_pages':0,'phases':['release_search']})

    def test_only_first_lane_drains_its_durable_discovery_retries(self):
        plan={'discovery':{'pages':0},'tags':{},'retry_discovery':True}
        worker=Mock();worker.run.return_value={'state':'drained'}
        discovery=Mock();discovery.retry_pending.return_value={'state':'drained'}
        with patch.object(jobs,'PlayDiscovery',return_value=discovery),patch.object(jobs,'Worker',return_value=worker),patch('builtins.print'):
            for lane in (0,1):
                self.assertEqual(jobs.work_lane(1,'google_play',7,900,lane=lane,lanes=50,plan=plan)['state'],'complete')
        discovery.retry_pending.assert_called_once()
        self.assertEqual(discovery.retry_pending.call_args.args[0],7)

    def test_capacity_wait_does_not_exhaust_page_retries(self):
        clock=FakeClock();seen=[];worker=Mock();worker.run.return_value={'state':'drained'}
        discovery=Mock()
        def page(plan,n,deadline):
            seen.append(n);clock.sleep(5)
            if n==0 and seen.count(0)<=5:raise CheckpointWait('writer busy')
            return {'page':n}
        discovery.run_page.side_effect=page
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':61},'tags':{}}),patch.object(jobs,'PlayDiscovery',return_value=discovery),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            result=jobs.work_lane(1,'google_play',0,900)
        self.assertEqual(result,{'state':'complete','discovery_pages':0,'phases':[]})
        self.assertEqual(seen.count(0),6);self.assertEqual(seen[:2],[0,60])

    def test_persistent_capacity_wait_keeps_unfinished_page_and_deadline(self):
        clock=FakeClock();worker=Mock();worker.run.return_value={'state':'drained'};discovery=Mock()
        def page(*args):clock.sleep(30);raise CheckpointWait('writer busy')
        discovery.run_page.side_effect=page
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':1},'tags':{}}),patch.object(jobs,'PlayDiscovery',return_value=discovery),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            result=jobs.work_lane(1,'google_play',0,120)
        self.assertEqual(result,{'state':'checkpointed','discovery_pages':1,'phases':[]})
        self.assertLessEqual(clock.now,220)

    def test_sixty_discovery_partitions_do_not_overlap(self):
        seen = []
        for slot in range(jobs.WORKERS):
            discovery = Mock()
            discovery.run_page.side_effect = lambda plan, page, deadline: seen.append(page) or {'page': page}
            worker = Mock();worker.run.return_value = {'state': 'drained'}
            with patch.object(jobs, 'bind_run'), patch.object(jobs, 'read_plan', return_value={'discovery': {'pages': 123}, 'tags': {}}), patch.object(jobs, 'PlayDiscovery', return_value=discovery), patch.object(jobs, 'Worker', return_value=worker), patch('builtins.print'):
                jobs.work(1, 'google_play', slot, 900)
        self.assertEqual(sorted(seen), list(range(123)))
        self.assertEqual(len(set(seen)), len(seen))
    def test_finalizer_checks_host_receipts(self):
        worker = Mock();worker.request.side_effect = [{'state': 'done'}, {'ready': False, 'pending': 1}]
        with patch.object(jobs, 'bind_run'), patch.object(jobs, 'read_plan'), patch.object(jobs, 'Worker', return_value=worker):
            with self.assertRaises(PendingWork):jobs.finalize(1, 'google_play')
    def test_finalizer_stops_on_incomplete_discovery(self):
        worker = Mock();worker.request.return_value = {'state': 'pending'}
        with patch.object(jobs, 'bind_run'), patch.object(jobs, 'read_plan'), patch.object(jobs, 'Worker', return_value=worker):
            with self.assertRaises(PendingWork):jobs.finalize(1, 'google_play')
        self.assertEqual(worker.request.call_count, 1)
    def test_finalizer_waits_for_durable_queue_to_commit(self):
        clock=FakeClock();worker=Mock()
        pending={'ready':False,'batches':{'queued':40},'scan_done':True,'discovery_done':True}
        worker.request.side_effect=[{'state':'done'},pending,pending,{'ready':True}]
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan'),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            jobs.finalize(1,'google_play')
        self.assertEqual(clock.now,110)
        self.assertEqual([c.args[0]['action'] for c in worker.request.call_args_list],['discovery-finish','status','status','status'])
    def test_finalizer_checkpoints_if_queue_cannot_drain_within_budget(self):
        clock=FakeClock();worker=Mock()
        pending={'ready':False,'batches':{'queued':40},'scan_done':True,'discovery_done':True}
        worker.request.side_effect=lambda r,d: {'state':'done'} if r['action']=='discovery-finish' else pending
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan'),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep):
            with self.assertRaises(PendingWork):jobs.finalize(1,'google_play')
        self.assertLess(clock.now,1600)
    def test_completed_steam_receipts_skip_recollection_after_lost_ack(self):
        worker=Mock();worker.request.side_effect=[{'state':'done'},{'ready':True}]
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'tags':{}}),patch.object(jobs,'Worker',return_value=worker),patch.object(jobs.steam_rankings,'assemble') as assemble,patch('builtins.print'):
            jobs.finalize(1,'steam')
        assemble.assert_not_called()
    def test_rank_lookup_batches_one_thousand_only_unknowns_resolve(self):
        packages=['steam:'+str(i) for i in range(1,2051)]
        calls=[];lookups=[];resolves=[]
        def request(payload,deadline):
            action=payload['action'];calls.append(action)
            if action=='discovery-finish':return {'state':'done'}
            if action=='status':return {'ready':calls.count('status')>1}
            if action=='ranking-known':
                lookups.append(payload['packages'])
                return {'packages':[p for p in payload['packages'] if p!='steam:1']}
            if action=='ranking-resolve':
                resolves.append(payload['packages']);return {'state':'resolved','packages':payload['packages']}
            if action=='ranking-status':return {'lists':['list']}
            self.fail(action)
        worker=Mock();worker.request.side_effect=request
        resolver=Mock();resolver.resolve.return_value=({'steam:1':{'appid':1}},{'steam:1':{'appid':1}}, {},100)
        snapshots=[{'list':'list','entries':[{'package':p,'position':i+1} for i,p in enumerate(packages)]}]
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'tags':{}}),patch.object(jobs,'Worker',return_value=worker),patch.object(jobs,'SteamDiscovery',return_value=resolver),patch.object(jobs.steam_rankings,'assemble',return_value={}),patch.object(jobs,'database_snapshots',return_value=snapshots),patch('builtins.print'):
            jobs.finalize(1,'steam')
        self.assertEqual([len(x) for x in lookups],[1000,1000,50]);self.assertEqual(resolves,[['steam:1']]);self.assertEqual(resolver.resolve.call_count,1)
    def test_prior_attempt_plan_is_reusable_only_with_same_run_and_commit(self):
        with tempfile.TemporaryDirectory() as directory:
            path=Path(directory)/'plan.json'
            plan={'cycle':1,'provider':'steam','workers':60,'github':{'run_id':'99','sha':'a'*40,'attempt':1},'tags':{'10':'Action'}}
            path.write_text(json.dumps(plan))
            with patch.object(jobs,'PLAN',path),patch.dict('os.environ',{'GITHUB_RUN_ID':'99','GITHUB_SHA':'a'*40,'GITHUB_RUN_ATTEMPT':'2'},clear=True):
                self.assertEqual(jobs.read_plan(1,'steam')['tags'],{10:'Action'})
                for field,value in [('run_id','100'),('sha','b'*40),('attempt',3),('attempt',True)]:
                    changed=json.loads(json.dumps(plan));changed['github'][field]=value;path.write_text(json.dumps(changed))
                    with self.assertRaises(ValueError):jobs.read_plan(1,'steam')
    def test_workflow_reruns_use_run_stable_artifacts_and_mask_before_env(self):
        import yaml
        for provider in ['google-play','steam']:
            raw=Path('.github/workflows/catalog-'+provider+'.yml').read_text()
            workflow=yaml.load(raw,Loader=yaml.BaseLoader)
            self.assertNotIn('PIPELINE_DISPATCH_TOKEN',workflow['env'])
            self.assertEqual(workflow['jobs']['workers']['strategy']['max-parallel'],'20')
            self.assertEqual(workflow['jobs']['workers']['strategy']['matrix']['worker'],[str(i) for i in range(60)])
            for name,job in workflow['jobs'].items():
                if name == 'single_game_test':
                    continue
                first=job['steps'][0]
                self.assertIn('GITHUB_EVENT_PATH',first['run'])
                self.assertLess(first['run'].index('::add-mask::'),first['run'].index("with open(os.environ['GITHUB_ENV']"))
                for step in job['steps']:
                    if 'actions/upload-artifact' in step.get('uses',''):
                        self.assertIn('github.run_id',step['with']['name'])
                        self.assertEqual(step['with']['overwrite'],'true')
                    if 'actions/download-artifact' in step.get('uses',''):
                        self.assertIn('github.run_id',step['with'].get('name',step['with'].get('pattern','')))
            self.assertNotIn('${{ github.run_attempt }}',raw)
    def test_steam_slot_zero_completes_without_ownership_collection(self):
        worker=Mock();worker.run.return_value={'state':'drained'}
        host=Mock(side_effect=AssertionError('Unexpected host request, including ownership collection'))
        with patch.object(jobs,'bind_run'),patch.object(jobs,'rpc',host),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':0},'tags':{}}),patch.object(jobs,'SteamDiscovery'),patch.object(jobs,'SteamWorker',return_value=worker),patch.object(jobs.steam_rankings,'worker') as rankings,patch('catalog_pipeline.steam_enrichment.PublicBuilds'),patch('time.monotonic',return_value=100),patch('builtins.print'):
            result=jobs.work(1,'steam',0,900)
        self.assertEqual(result,{'state':'complete','discovery_pages':0,'phases':[]})
        worker.run.assert_called_once()
        rankings.assert_called_once_with(jobs.RANKS,0,deadline=995)
        host.assert_not_called()
    def test_refresh_starts_first_and_interleaves_with_discovery(self):
        clock=FakeClock();events=[];worker=Mock(pending_payload=None);discovery=Mock()
        def refresh(seconds):
            events.append(('refresh',clock.time(),seconds))
            if worker.run.call_count==1:
                clock.sleep(seconds-65);raise PendingWork('slice ended')
            clock.sleep(3);return {'state':'drained'}
        def page(plan,n,deadline):events.append(('page',clock.time(),n));clock.sleep(5);return {'page':n}
        worker.run.side_effect=refresh;discovery.run_page.side_effect=page
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':181},'tags':{}}),patch.object(jobs,'PlayDiscovery',return_value=discovery),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            jobs.work(1,'google_play',0,900)
        self.assertEqual(events[0],('refresh',100,180))
        self.assertEqual([e[2] for e in events if e[0]=='page'],[0,60,120,180])
        self.assertLessEqual(next(e[1] for e in events if e[0]=='page'),280)
        self.assertEqual(worker.run.call_count,2)
    def test_poisoned_page_does_not_starve_later_pages_or_refresh(self):
        clock=FakeClock();pages=[];events=[];discovery=Mock()
        def run_page(plan,page,deadline):
            pages.append(page);clock.sleep(1)
            if page==0:raise PendingWork('malformed listing')
            return {'page':page}
        discovery.run_page.side_effect=run_page
        worker=Mock();worker.run.side_effect=lambda seconds:events.append('refresh') or {'state':'drained'}
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':121},'tags':{}}),patch.object(jobs,'PlayDiscovery',return_value=discovery),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            with self.assertRaisesRegex(PendingWork,'page:0.*malformed listing'):jobs.work(1,'google_play',0,900)
        self.assertEqual(pages[:5],[0,60,120,0,0]);self.assertTrue(all(p==0 for p in pages[5:]));self.assertLessEqual(clock.time(),1000);self.assertEqual(events,['refresh'])
    def test_transient_page_recovers_after_old_three_pass_limit(self):
        clock=FakeClock();pages=[];discovery=Mock();worker=Mock(pending_payload=None)
        worker.run.return_value={'state':'drained'}
        def page(plan,n,deadline):
            pages.append(n);clock.sleep(1)
            if n==0 and pages.count(0)<=4:raise PendingWork('Provider response unavailable')
            return {'page':n}
        discovery.run_page.side_effect=page
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':61},'tags':{}}),patch.object(jobs,'PlayDiscovery',return_value=discovery),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            result=jobs.work(1,'google_play',0,900)
        self.assertEqual(result['state'],'complete');self.assertEqual(pages.count(0),5);self.assertEqual(pages.count(60),1)

    def test_slow_discovery_page_can_borrow_remaining_budget_after_refresh_drains(self):
        clock=FakeClock();deadlines=[];worker=Mock(pending_payload=None);discovery=Mock()
        def refresh(seconds):
            if worker.run.call_count==1:clock.sleep(115);raise PendingWork('slice ended')
            clock.sleep(3);return {'state':'drained'}
        def page(plan,n,deadline):
            deadlines.append(deadline)
            if len(deadlines)==1:clock.now=deadline-35;raise PendingWork('page slice ended')
            clock.sleep(400);return {'page':n}
        worker.run.side_effect=refresh;discovery.run_page.side_effect=page
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':1},'tags':{}}),patch.object(jobs,'PlayDiscovery',return_value=discovery),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            jobs.work(1,'google_play',0,900)
        self.assertEqual(deadlines,[395,995]);self.assertLess(clock.time(),1000)
    def test_transient_page_failure_recovers_without_false_completion(self):
        clock=FakeClock();discovery=Mock();discovery.run_page.side_effect=[OSError('timeout'),{'page':0}]
        worker=Mock();worker.run.return_value={'state':'drained'}
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':1},'tags':{}}),patch.object(jobs,'PlayDiscovery',return_value=discovery),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            jobs.work(1,'google_play',0,900)
        self.assertEqual(discovery.run_page.call_count,2);worker.run.assert_called_once()
    def test_slow_rankings_borrow_budget_without_blocking_refresh_or_discovery(self):
        clock=FakeClock();deadlines=[];events=[];worker=Mock();worker.run.return_value={'state':'drained'};discovery=Mock()
        def rankings(folder,slot,deadline):
            deadlines.append(deadline)
            if len(deadlines)==1:clock.now=deadline-35;raise jobs.steam_rankings.RankingValidationTimeout('slow source')
            clock.sleep(350)
        discovery.run_page.side_effect=lambda *a:events.append('discovery') or {'page':1}
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':2},'tags':{}}),patch.object(jobs,'SteamDiscovery',return_value=discovery),patch.object(jobs,'SteamWorker',return_value=worker),patch.object(jobs.steam_rankings,'worker',side_effect=rankings),patch('catalog_pipeline.steam_enrichment.PublicBuilds'),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            jobs.work(1,'steam',1,900)
        self.assertEqual(deadlines,[400,995]);self.assertEqual(events,['discovery']);worker.run.assert_called_once()
    def test_pending_refresh_and_unvisited_pages_remain_pending_at_deadline(self):
        clock=FakeClock();worker=Mock();discovery=Mock();budgets=[]
        def refresh(seconds):budgets.append(seconds);clock.sleep(seconds);raise PendingWork('lease pending')
        worker.run.side_effect=refresh
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':1},'tags':{}}),patch.object(jobs,'PlayDiscovery',return_value=discovery),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            with self.assertRaisesRegex(PendingWork,'refresh'):jobs.work(1,'google_play',0,120)
        self.assertEqual(budgets,[80]);discovery.run_page.assert_not_called();self.assertLess(clock.time(),220)
    def test_invalid_phase_return_is_not_completion(self):
        worker=Mock();worker.run.return_value={'state':'pending'}
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':0},'tags':{}}),patch.object(jobs,'PlayDiscovery'),patch.object(jobs,'Worker',return_value=worker),patch('builtins.print'):
            with self.assertRaisesRegex(RuntimeError,'refresh slice'):jobs.work(1,'google_play',0,900)
    def test_rank_worker_network_calls_have_deadline(self):
        with tempfile.TemporaryDirectory() as directory:
            folder=Path(directory);(folder/'plan.json').write_text(json.dumps({'tasks':[['list',100]],'first':{}}))
            with patch.object(jobs.steam_rankings,'fetch',return_value={'rows':[],'total':100}) as fetch,patch('time.monotonic',return_value=1),patch('time.sleep'),patch('builtins.print'):
                jobs.steam_rankings.worker(folder,0,deadline=2)
                fetch.assert_called_once_with('list',100,deadline=2)
            with patch.object(jobs.steam_rankings,'fetch') as fetch,patch('time.monotonic',return_value=3):
                with self.assertRaises(jobs.steam_rankings.RankingValidationTimeout):jobs.steam_rankings.worker(folder,0,deadline=2)
                fetch.assert_not_called()
    def test_clean_refresh_budget_returns_checkpoint_without_completion(self):
        clock=FakeClock();worker=Mock();discovery=Mock()
        def refresh(seconds):clock.sleep(seconds);raise BudgetExhausted('clean boundary')
        worker.run.side_effect=refresh
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':1},'tags':{}}),patch.object(jobs,'PlayDiscovery',return_value=discovery),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            result=jobs.work(1,'google_play',0,120)
        self.assertEqual(result,{'state':'checkpointed','discovery_pages':1,'phases':['refresh']})
        discovery.run_page.assert_not_called()
    def test_clean_later_slice_does_not_erase_unresolved_source_failure(self):
        clock=FakeClock();worker=Mock()
        def refresh(seconds):
            clock.sleep(seconds)
            if worker.run.call_count==1:raise PendingWork('provider outage')
            raise BudgetExhausted('clean boundary')
        worker.run.side_effect=refresh
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':0},'tags':{}}),patch.object(jobs,'PlayDiscovery'),patch.object(jobs,'Worker',return_value=worker),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            with self.assertRaisesRegex(PendingWork,'provider outage'):jobs.work(1,'google_play',0,900)
        self.assertGreater(worker.run.call_count,1)
    def test_checkpoint_finalizer_never_assembles_incomplete_rankings(self):
        worker=Mock();worker.request.return_value={'ready':False,'pending':1}
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan'),patch.object(jobs,'Worker',return_value=worker),patch.object(jobs.steam_rankings,'assemble') as assemble,patch('builtins.print') as output:
            jobs.finalize(1,'steam',[{'state':'checkpointed'}])
        assemble.assert_not_called()
        self.assertEqual(worker.request.call_args.args[0]['action'],'status')
        report=json.loads(output.call_args.args[0]);self.assertFalse(report['ready']);self.assertEqual(report['state'],'checkpointed')
    def test_checkpoint_reports_require_all_slots_and_same_run(self):
        github={'run_id':'99','sha':'a'*40,'attempt':1}
        with tempfile.TemporaryDirectory() as directory,patch.object(jobs,'RANKS',Path(directory)),patch.object(jobs,'provenance',return_value=github),patch('builtins.print'):
            for slot in range(60):jobs.save_report(1,'steam',slot,{'state':'complete','discovery_pages':0,'phases':[]})
            self.assertEqual(len(jobs.read_reports(1,'steam')),60)
            path=Path(directory)/'checkpoint-59.json';original=json.loads(path.read_text())
            for key,value in [('slot',58),('provider','google_play'),('state','checkpointed'),('github',{**github,'run_id':'98'})]:
                path.write_text(json.dumps({**original,key:value}))
                with self.assertRaises(ValueError):jobs.read_reports(1,'steam')
            path.unlink()
            with self.assertRaises(FileNotFoundError):jobs.read_reports(1,'steam')

    def test_actual_worker_clean_boundary_is_distinct_from_host_failure(self):
        from catalog_pipeline.worker import Worker
        clock=FakeClock()
        with self.assertRaises(BudgetExhausted):Worker(1,Mock(),clock=clock.time,sleep=clock.sleep).run(60)
        def failed(*args):raise OSError('host unavailable')
        with self.assertRaises(PendingWork) as error:Worker(1,failed,clock=clock.time,sleep=clock.sleep).run(120)
        self.assertNotIsInstance(error.exception,BudgetExhausted)
    def test_checkpoint_artifact_exists_even_without_ranking_partition(self):
        import yaml
        for provider in ['google-play','steam']:
            config=yaml.load(Path('.github/workflows/catalog-'+provider+'.yml').read_text(),Loader=yaml.BaseLoader)
            uploads=[step for step in config['jobs']['workers']['steps'] if step.get('uses','').startswith('actions/upload-artifact')]
            self.assertEqual(len(uploads),1)
            self.assertIn('pipeline-rankings/checkpoint-*.json',uploads[0]['with']['path'])
            recovery=[step for step in config['jobs']['workers']['steps'] if step.get('run')=='python setup_steam_ssh.py']
            self.assertEqual(len(recovery),1)
            self.assertEqual(recovery[0]['env']['STEAM_SYNC_SSH_KEY'],'${{ secrets.STEAM_SYNC_SSH_KEY }}')

    def test_bad_provenance_rejected_locally(self):
        for bad in [{'GITHUB_RUN_ID':'0'}, {'GITHUB_RUN_ID':'１２'}, {'GITHUB_SHA':'z'*40}, {'GITHUB_RUN_ATTEMPT':'-1'}]:
            with patch.dict('os.environ',{'GITHUB_RUN_ID':'9','GITHUB_SHA':'a'*40,'GITHUB_RUN_ATTEMPT':'1',**bad},clear=True):
                with self.assertRaises(ValueError):jobs.provenance()
    def test_provenance_requires_github_run(self):
        with patch.dict('os.environ', {}, clear=True):
            with self.assertRaises(ValueError):jobs.provenance()


if __name__ == '__main__':unittest.main()
