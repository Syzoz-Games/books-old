import time
import unittest
from unittest.mock import Mock, patch
from catalog_pipeline.steam_discovery import SteamDiscovery
from catalog_pipeline.worker import PendingWork
from test_pipeline_steam import fixture


class SteamDiscoveryTests(unittest.TestCase):
    def test_bad_query_response_is_retried_without_saving_partial_page(self):
        from http.client import IncompleteRead
        for error in (ValueError('Invalid Steam discovery identity'),IncompleteRead(b'partial')):
            resolver=self.resolver();resolver.call=Mock(return_value={'page':None})
            with patch('catalog_pipeline.steam_discovery.query_page',side_effect=error):
                with self.assertRaisesRegex(PendingWork,'Steam query page 1579 unavailable'):
                    resolver.run_page({},1579,time.monotonic()+120)
            self.assertEqual([c.args[0] for c in resolver.call.call_args_list],['discovery-page-current'])
            resolver.call.side_effect=[{'page':None},{'packages':[],'processed':0}]
            with patch('catalog_pipeline.steam_discovery.query_page',return_value=([],157900)):
                self.assertEqual(resolver.run_page({},1579,time.monotonic()+120),{'page':1579,'processed':0})

    def test_superseded_retry_fetches_current_work_without_resubmitting_old_payload(self):
        resolver=self.resolver();calls=[];rounds=[['steam:10'],['steam:20'],[]]
        def call(action,deadline,**fields):
            calls.append((action,fields))
            if action=='discovery-retry-current':return {'packages':rounds.pop(0)}
            return {'state':'superseded','processed':0} if fields['packages']==['steam:10'] else {'state':'committed','processed':1}
        resolver.call=call
        with patch.object(resolver,'resolve',return_value=({}, {}, {}, 123)):
            result=resolver.retry_pending(0,time.monotonic()+120)
        self.assertEqual(result['retried_discovery_identities'],1)
        self.assertEqual([f['packages'] for a,f in calls if a=='discovery-retry-submit'],[['steam:10'],['steam:20']])

    def test_verified_alias_is_audited_without_importing_either_identity(self):
        item={**fixture(),'appid':20,'store_url_path':'app/20/Canonical_game'}
        with patch('catalog_pipeline.steam_discovery.fetch_items',return_value={10:item}) as fetch:
            rows,details,excluded,_=self.resolver().resolve(['steam:10'],[],time.monotonic()+90)
        self.assertEqual(fetch.call_count,1)
        self.assertEqual((rows,details),({},{}))
        self.assertEqual(excluded,{'steam:10':{'evidence':'steam_identity_alias','success':1,'appid':10,'canonical_appid':20,'store_url_path':'app/20/Canonical_game'}})

    def test_unconfirmed_windows_is_durable_unknown_not_ineligible(self):
        item=fixture();item['platforms']={'mac':True}
        with patch('catalog_pipeline.steam_discovery.fetch_items',return_value={10:item}) as fetch:
            rows,details,excluded,_=self.resolver().resolve(['steam:10'],[],time.monotonic()+90)
        self.assertEqual(fetch.call_count,3)
        self.assertEqual((rows,details),({},{}))
        self.assertEqual(excluded,{'steam:10':{'evidence':'steam_platform_unavailable','success':1,'appid':10,'windows':None}})

    def test_platform_recovered_on_retry_is_imported(self):
        item=fixture();item['platforms']={}
        with patch('catalog_pipeline.steam_discovery.fetch_items',side_effect=[{10:item},{10:fixture()}]):
            rows,_,excluded,_=self.resolver().resolve(['steam:10'],[],time.monotonic()+90)
        self.assertIn('steam:10',rows);self.assertEqual(excluded,{})

    def test_empty_title_retries_then_returns_explicit_incomplete_evidence(self):
        item=fixture();item['name']=''
        with patch('catalog_pipeline.steam_discovery.fetch_items',return_value={10:item}) as fetch:
            rows,details,excluded,_=self.resolver().resolve(['steam:10'],[],time.monotonic()+90)
        self.assertEqual(fetch.call_count,3)
        self.assertEqual((rows,details),({},{}))
        self.assertEqual(excluded,{'steam:10':{'evidence':'steam_title_unavailable','success':1,'appid':10,'title':''}})

    def test_recovered_title_clears_transient_incomplete_result(self):
        item=fixture();item['name']=''
        with patch('catalog_pipeline.steam_discovery.fetch_items',side_effect=[{10:item},{10:fixture()}]):
            rows,_,excluded,_=self.resolver().resolve(['steam:10'],[],time.monotonic()+90)
        self.assertIn('steam:10',rows);self.assertEqual(excluded,{})

    def test_durable_retry_uses_current_source_and_checks_receipt(self):
        resolver=self.resolver();submitted=[]
        def call(action,deadline,**fields):
            if action=='discovery-retry-current':return {'packages':[] if submitted else ['steam:10']}
            submitted.append(fields);return {'state':'committed','processed':1}
        resolver.call=call
        with patch('catalog_pipeline.steam_discovery.fetch_items',return_value={10:fixture()}):
            result=resolver.retry_pending(0,time.monotonic()+120)
        self.assertEqual(result['retried_discovery_identities'],1)
        self.assertEqual(submitted[0]['records'][0]['appid'],10)

    def resolver(self, source=None):
        return SteamDiscovery(1, lambda *a: None, free_status=source, sleep=lambda _:None)

    def test_shared_supplement_observes_paid_on_each_new_resolution(self):
        source = Mock();source.fetch.return_value = {10:False}
        resolver = self.resolver(source)
        item = fixture();del item['is_free']
        with patch('catalog_pipeline.steam_discovery.fetch_items', return_value={10:item}):
            for _ in range(2):
                rows, details, _, _ = resolver.resolve(['steam:10'], [], time.monotonic()+60)
                self.assertIs(rows['steam:10']['is_free'], False)
                self.assertIs(details['steam:10']['is_free'], False)
        self.assertEqual(source.fetch.call_count, 2)
        self.assertLessEqual(source.fetch.call_args.kwargs['timeout'],10)

    def test_unavailable_retries_then_excludes_without_claiming_removed(self):
        with patch('catalog_pipeline.steam_discovery.fetch_items', return_value={10:{'id':10,'success':15}}) as fetch:
            rows, details, excluded, _ = self.resolver().resolve(['steam:10'], [], time.monotonic()+60)
        self.assertEqual(fetch.call_count,3)
        self.assertEqual(excluded,{'steam:10':{'appid':10,'success':15,'evidence':'steam_listing_unavailable'}})
        self.assertEqual((rows,details),({},{}))

    def test_transient_unavailable_followed_by_success_is_not_excluded(self):
        with patch('catalog_pipeline.steam_discovery.fetch_items', side_effect=[{10:{'id':10,'success':2}},{10:fixture()}]):
            rows, _, excluded, _ = self.resolver().resolve(['steam:10'], [], time.monotonic()+60)
        self.assertIn('steam:10',rows)
        self.assertEqual(excluded,{})

    def test_generic_network_or_mismatched_response_remains_pending(self):
        for response in [{},{10:{'id':11,'success':2}}, {10:{'id':10,'success':False}}]:
            with patch('catalog_pipeline.steam_discovery.fetch_items', return_value=response):
                with self.assertRaises(PendingWork):
                    self.resolver().resolve(['steam:10'], [], time.monotonic()+60)
        with patch('catalog_pipeline.steam_discovery.fetch_items', side_effect=OSError('unavailable')):
            with self.assertRaises(PendingWork):self.resolver().resolve(['steam:10'], [], time.monotonic()+60)


if __name__ == '__main__':unittest.main()
