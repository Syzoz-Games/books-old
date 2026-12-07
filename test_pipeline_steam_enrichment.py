import time
import threading
import unittest
from unittest.mock import patch
from catalog_pipeline.steam_enrichment import build_fields, PublicBuilds, FreeStatus, _PublicBuildSession
from catalog_pipeline.steam_worker import SteamWorker

class BuildEnrichmentTests(unittest.TestCase):
    def fixture(self):
        return {'common':{'name':'Test','type':'game'}, 'depots':{
            'branches':{'public':{'buildid':'456','timebuildupdated':int(time.time())}},
            '100':{'config':{'oslist':'windows','osarch':'64','language':'english'},
                   'manifests':{'public':{'download':'2345'}}},
            '101':{'dlcappid':1,'manifests':{'public':{'download':'99999'}}}}}
    def test_failed_login_disconnects_partial_session_and_keeps_primary_work(self):
        class Client:
            disconnected=False
            def anonymous_login(self):return 2
            def disconnect(self):self.disconnected=True;raise OSError('cleanup failed')
        client=Client();builds=_PublicBuildSession()
        with patch('steam.client.SteamClient',return_value=client):
            values,error=builds.fetch([10],timeout=1)
        self.assertEqual(values,{})
        self.assertEqual(error,'temporarily_unavailable')
        self.assertTrue(client.disconnected)
        self.assertIsNone(builds.client)
    def test_optional_engine_failure_does_not_discard_primary_listing(self):
        class Builds:
            def fetch(self,ids,timeout):return {},'temporarily_unavailable'
        def engines(*args,**kwargs):raise OSError('source unavailable')
        worker=SteamWorker(1,lambda *a:None,builds=Builds(),engines_fn=engines,clock=lambda:0)
        records={'steam:1':{'row':{'appid':1,'rating_count':0},'detail':{'appid':1}}}
        self.assertEqual(worker.enrich_records(records,100),records)
        self.assertEqual(records['steam:1']['row']['rating_count'],0)
    def test_free_status_inflight_cap_survives_batch_timeout(self):
        gate=threading.Event();lock=threading.Lock();seen=[];active=[0,0]
        def fetch(appid,deadline):
            with lock:
                seen.append(appid);active[0]+=1;active[1]=max(active)
            gate.wait(1)
            with lock:active[0]-=1
            return appid%2==1
        source=FreeStatus(fetch)
        try:
            started=time.monotonic()
            self.assertEqual(source.fetch([1,2,3],timeout=.02),{})
            self.assertEqual(source.fetch([4,5],timeout=.02),{})
            self.assertLess(time.monotonic()-started,.5)
            self.assertEqual(seen,[1,2]);self.assertLessEqual(active[1],2)
            gate.set()
            for future in list(source.active):future.result(timeout=1)
            self.assertEqual(source.fetch([4,5],timeout=1),{4:False,5:True})
            self.assertNotIn(3,seen)
        finally:gate.set();source.close()
    def test_explicit_paid_status_updates_both_observation_documents(self):
        class Flags:
            def fetch(self,ids,timeout):return {10:False}
        worker=SteamWorker(1,lambda *a:None,free_status=Flags(),clock=lambda:0)
        records={'steam:10':{'row':{'appid':10,'price':'$9.99'},'detail':{'appid':10,'is_free':None}}}
        result=worker.enrich_records(records,100)
        self.assertIs(result['steam:10']['row']['is_free'],False)
        self.assertIs(result['steam:10']['detail']['is_free'],False)
        self.assertEqual(result['steam:10']['row']['price'],'$9.99')
    def test_verified_build_and_base_download_only(self):
        result=build_fields(1,self.fixture())
        self.assertEqual(result['version'],'Build 456')
        self.assertEqual(result['size'],2345)
        self.assertEqual(result['updated_source'],'steam_public_build')
        self.assertNotIn('name',result)
    def test_unknown_and_restricted_preserve_saved_fields(self):
        self.assertEqual(build_fields(1,{}),{})
        fixture=self.fixture();fixture['_missing_token']=True
        self.assertEqual(build_fields(1,fixture),{})
    def test_optional_enrichment_keeps_primary_rating(self):
        class Builds:
            def fetch(self, ids, timeout):return {1:{'version':'Build 456'}},None
        def engines(rows,deadline,allow_fallbacks):
            self.assertFalse(allow_fallbacks)
            rows[0]['architectures']=['Unity']
        worker=SteamWorker(1,lambda *a:None,builds=Builds(),engines_fn=engines,clock=lambda:0)
        records={'steam:1':{'row':{'appid':1,'rating':4.5,'rating_count':100},'detail':{'appid':1}}}
        result=worker.enrich_records(records,100)
        self.assertEqual(result['steam:1']['row'],{'appid':1,'rating':4.5,'rating_count':100,'version':'Build 456','architectures':['Unity']})
    def test_missing_depots_is_not_zero_size(self):
        fixture=self.fixture();del fixture['depots']
        self.assertEqual(build_fields(1,fixture),{})
    def test_invalid_size_does_not_erase_valid_build(self):
        fixture=self.fixture();fixture['depots']['100']['manifests']['public']['download']='bad'
        fields=build_fields(1,fixture)
        self.assertNotIn('size',fields)
        self.assertEqual(fields['version'],'Build 456')

if __name__=='__main__':unittest.main()
