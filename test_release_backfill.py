import copy
import io
import unittest
from unittest.mock import Mock, patch
from catalog_pipeline.release_backfill import run_worker
from catalog_pipeline.appstorespy import ReleaseResults, outcome
from catalog_pipeline.worker import fetch_play
from test_play_database_contract import fixture, response, PACKAGE


class ReleaseBackfillTests(unittest.TestCase):
    def test_existing_refresh_never_queries_sources_or_emits_release_fields(self):
        with patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(response(fixture()))) as network, \
             patch('catalog_pipeline.worker.fetch_appstorespy_releases',side_effect=AssertionError('Existing game must not query dates')):
            records,errors=fetch_play([PACKAGE])
        self.assertFalse(errors)
        self.assertEqual(network.call_count,1)
        self.assertFalse(set(records[PACKAGE]['play']) & {'release_ts','release_date','release_source','release_fallback_ts','appstorespy_check'})
        self.assertIn('install_count',records[PACKAGE]['play'])

    def test_interrupted_save_replays_same_dates_without_refetch(self):
        now=[0.0];submits=[];claims=[{'state':'leased','lease_token':'a'*64,'packages':[PACKAGE]},{'state':'done'}]
        def call(request,timeout):
            if request['action']=='claim':return claims.pop(0)
            submits.append(copy.deepcopy(request))
            if len(submits)==1:raise OSError('Lost acknowledgement')
            return {'state':'committed'}
        fetch=Mock(return_value=ReleaseResults({PACKAGE:outcome('found','released',{'release_ts':1541030400,'release_date':'2018-11-01','release_source':'appstorespy'})}))
        r=run_worker(1,0,300,call=call,fetch=fetch,clock=lambda:now[0],sleep=lambda n:now.__setitem__(0,now[0]+n),cooldown=lambda:0)
        self.assertEqual(r['state'],'completed');self.assertEqual(r['counts']['found'],1)
        self.assertEqual(submits[0],submits[1]);fetch.assert_called_once()
        self.assertEqual(set(submits[0]),{'action','run','slot','lease_token','results','retry_after'})

    def test_cooldown_retains_unclaimed_work_and_checkpoints_at_runtime_limit(self):
        now=[0.0];call=Mock();fetch=Mock()
        r=run_worker(1,59,300,call=call,fetch=fetch,clock=lambda:now[0],sleep=lambda n:now.__setitem__(0,now[0]+n),cooldown=lambda:900)
        self.assertEqual(r['state'],'checkpointed');call.assert_not_called();fetch.assert_not_called()

    def test_throttled_results_are_submitted_as_retries_not_missing(self):
        now=[0.0];saved=[]
        def call(r,timeout):
            if r['action']=='submit':saved.append(r);return {'state':'committed'}
            if saved:return {'state':'done'}
            return {'state':'leased','lease_token':'b'*64,'packages':[PACKAGE]}
        fetch=Mock(return_value=ReleaseResults({PACKAGE:outcome('retry','http_429')}))
        r=run_worker(1,0,300,call=call,fetch=fetch,clock=lambda:now[0],sleep=lambda n:now.__setitem__(0,now[0]+n),cooldown=lambda:0)
        self.assertEqual(saved[0]['results'][PACKAGE]['state'],'retry')
        self.assertEqual(r['counts']['missing'],0)


if __name__=='__main__':unittest.main()
