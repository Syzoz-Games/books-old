import json
import tempfile
from pathlib import Path
import unittest
from unittest.mock import Mock, patch
from catalog_pipeline import jobs
from catalog_pipeline.worker import PendingWork


class JobsTests(unittest.TestCase):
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
            for job in workflow['jobs'].values():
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
        discovery=Mock();worker=Mock();worker.run.return_value={'state':'drained'}
        owners=Mock();owners.run.side_effect=lambda deadline:events.append(('owners',deadline))
        with patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'discovery':{'pages':0},'tags':{}}),patch.object(jobs,'SteamDiscovery',return_value=discovery),patch.object(jobs,'SteamWorker',return_value=worker),patch.object(jobs.steam_rankings,'worker',side_effect=lambda folder,slot,deadline:events.append(('rankings',deadline))),patch('catalog_pipeline.steam_owners.SteamOwners',return_value=owners),patch('catalog_pipeline.steam_enrichment.PublicBuilds'),patch('time.monotonic',return_value=100),patch('builtins.print'):
            jobs.work(1,'steam',0,900)
        self.assertEqual(events,[('rankings',880),('owners',880)])
    def test_rank_worker_network_calls_have_deadline(self):
        with tempfile.TemporaryDirectory() as directory:
            folder=Path(directory);(folder/'plan.json').write_text(json.dumps({'tasks':[['list',100]],'first':{}}))
            with patch.object(jobs.steam_rankings,'fetch',return_value={'rows':[],'total':100}) as fetch,patch('time.monotonic',return_value=1),patch('time.sleep'),patch('builtins.print'):
                jobs.steam_rankings.worker(folder,0,deadline=2)
                fetch.assert_called_once_with('list',100,deadline=2)
            with patch.object(jobs.steam_rankings,'fetch') as fetch,patch('time.monotonic',return_value=3):
                with self.assertRaises(jobs.steam_rankings.RankingValidationTimeout):jobs.steam_rankings.worker(folder,0,deadline=2)
                fetch.assert_not_called()
    def test_bad_provenance_rejected_locally(self):
        for bad in [{'GITHUB_RUN_ID':'0'}, {'GITHUB_RUN_ID':'１２'}, {'GITHUB_SHA':'z'*40}, {'GITHUB_RUN_ATTEMPT':'-1'}]:
            with patch.dict('os.environ',{'GITHUB_RUN_ID':'9','GITHUB_SHA':'a'*40,'GITHUB_RUN_ATTEMPT':'1',**bad},clear=True):
                with self.assertRaises(ValueError):jobs.provenance()
    def test_provenance_requires_github_run(self):
        with patch.dict('os.environ', {}, clear=True):
            with self.assertRaises(ValueError):jobs.provenance()


if __name__ == '__main__':unittest.main()
