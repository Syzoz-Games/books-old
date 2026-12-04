import json
import tempfile
from pathlib import Path
import unittest
from unittest.mock import Mock, patch
from catalog_pipeline import jobs
from catalog_pipeline.worker import PendingWork, BudgetExhausted, CheckpointWait


class FakeClock:
    def __init__(self, now=100):self.now=float(now)
    def time(self):return self.now
    def sleep(self, seconds):self.now+=seconds


class JobsTests(unittest.TestCase):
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
            self.assertEqual(workflow['jobs']['workers']['strategy']['max-parallel'],'60')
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
    def test_steam_ranking_budget_propagates_before_ownership(self):
        events=[]
        worker=Mock();worker.run.return_value={'state':'drained'}
        owners=Mock();owners.run.side_effect=lambda deadline:events.append(('owners',deadline)) or {'state':'done'}
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':0},'tags':{}}),patch.object(jobs,'SteamDiscovery'),patch.object(jobs,'SteamWorker',return_value=worker),patch.object(jobs.steam_rankings,'worker',side_effect=lambda folder,slot,deadline:events.append(('rankings',deadline))),patch('catalog_pipeline.steam_owners.SteamOwners',return_value=owners),patch('catalog_pipeline.steam_enrichment.PublicBuilds'),patch('time.monotonic',return_value=100),patch('builtins.print'):
            jobs.work(1,'steam',0,900)
        self.assertEqual(events,[('rankings',400),('owners',995)])
    def test_refresh_starts_first_and_interleaves_with_discovery(self):
        clock=FakeClock();events=[];worker=Mock();discovery=Mock()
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
        self.assertEqual(pages,[0,60,120,0,0]);self.assertEqual(events,['refresh'])
    def test_slow_discovery_page_can_borrow_remaining_budget_after_refresh_drains(self):
        clock=FakeClock();deadlines=[];worker=Mock();discovery=Mock()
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
    def test_pending_steam_owners_yield_back_to_refresh(self):
        clock=FakeClock();events=[];owners=Mock();worker=Mock()
        def refresh(seconds):
            events.append(('refresh',clock.time()))
            if worker.run.call_count==1:clock.sleep(115);raise PendingWork('slice ended')
            clock.sleep(3);return {'state':'drained'}
        def owner(until):
            events.append(('owners',clock.time(),until))
            if owners.run.call_count==1:clock.now=until-65;raise PendingWork('owner slice ended')
            return {'state':'done'}
        worker.run.side_effect=refresh;owners.run.side_effect=owner
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':0},'tags':{}}),patch.object(jobs,'SteamDiscovery'),patch.object(jobs,'SteamWorker',return_value=worker),patch.object(jobs.steam_rankings,'worker',side_effect=lambda *a,**kw:events.append(('rankings',clock.time()))),patch('catalog_pipeline.steam_owners.SteamOwners',return_value=owners),patch('catalog_pipeline.steam_enrichment.PublicBuilds'),patch('time.monotonic',side_effect=clock.time),patch('time.sleep',side_effect=clock.sleep),patch('builtins.print'):
            jobs.work(1,'steam',0,900)
        self.assertEqual([e[0] for e in events],['refresh','rankings','owners','refresh','owners'])
        self.assertEqual(events[2][2]-events[2][1],240)
        self.assertEqual(owners.run.call_count,2)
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
    def test_actual_owner_source_failure_is_not_clean_budget(self):
        from catalog_pipeline.steam_owners import SteamOwners
        clock=FakeClock()
        def rpc(payload,timeout):
            return {'state':'pending','next_page':0} if payload['action']=='owners-state' else {'state':'reserved','checked_at':100}
        def fetch(*args,**kwargs):clock.sleep(40);raise OSError('source failed')
        with self.assertRaises(PendingWork) as error:SteamOwners(1,rpc,fetch=fetch,clock=clock.time,sleep=clock.sleep).run(200)
        self.assertNotIsInstance(error.exception,BudgetExhausted)
        with self.assertRaises(BudgetExhausted):SteamOwners(1,rpc,clock=lambda:135).run(200)
    def test_checkpoint_artifact_exists_even_without_ranking_partition(self):
        import yaml
        for provider in ['google-play','steam']:
            config=yaml.load(Path('.github/workflows/catalog-'+provider+'.yml').read_text(),Loader=yaml.BaseLoader)
            uploads=[step for step in config['jobs']['workers']['steps'] if step.get('uses','').startswith('actions/upload-artifact')]
            self.assertEqual(len(uploads),1)
            self.assertIn('pipeline-rankings/checkpoint-*.json',uploads[0]['with']['path'])
            self.assertNotIn('setup_steam_ssh.py', str(config))
            self.assertNotIn('STEAM_SYNC_SSH_KEY', str(config))

    def test_bad_provenance_rejected_locally(self):
        for bad in [{'GITHUB_RUN_ID':'0'}, {'GITHUB_RUN_ID':'１２'}, {'GITHUB_SHA':'z'*40}, {'GITHUB_RUN_ATTEMPT':'-1'}]:
            with patch.dict('os.environ',{'GITHUB_RUN_ID':'9','GITHUB_SHA':'a'*40,'GITHUB_RUN_ATTEMPT':'1',**bad},clear=True):
                with self.assertRaises(ValueError):jobs.provenance()
    def test_provenance_requires_github_run(self):
        with patch.dict('os.environ', {}, clear=True):
            with self.assertRaises(ValueError):jobs.provenance()


if __name__ == '__main__':unittest.main()
