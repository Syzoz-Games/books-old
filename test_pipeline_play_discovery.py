import io
import json
import unittest
from urllib.error import HTTPError
from unittest.mock import patch
from catalog_pipeline.discovery import PlayDiscovery
from catalog_pipeline.worker import PendingWork, fetch_play
from play_discovery import get, sitemap_url

class PlayDiscoveryURLs(unittest.TestCase):
    def test_actual_published_filename(self):
        self.assertEqual(sitemap_url("2026-12-02_123456789",4,80),"https://play.google.com/sitemaps/play_sitemaps_2026-12-02_123456789-00004-of-80.xml.gz")
    def test_worker_uses_shared_builder(self):
        worker=PlayDiscovery(1,lambda payload,timeout:({"pages":[]} if payload["action"]=="discovery-pages-current" else {"processed":0}),clock=lambda:0)
        with patch("catalog_pipeline.discovery.sitemap",return_value=([],{})) as fetch:
            worker.run_page({"snapshot":"2026-12-02_123456789","pages":80},4,120)
        fetch.assert_called_once_with(sitemap_url("2026-12-02_123456789",4,80),deadline=85)

class PlayDiscoveryRetryTests(unittest.TestCase):
    def test_superseded_retry_reloads_pending_list(self):
        calls=[];pending=[['com.example.first'],['com.example.second'],[]]
        def rpc(payload,timeout):
            calls.append(payload)
            if payload['action']=='discovery-retry-current':return {'packages':pending.pop(0)}
            return {'state':'superseded','processed':0} if payload['packages']==['com.example.first'] else {'state':'committed','processed':1}
        worker=PlayDiscovery(1,rpc,clock=lambda:0)
        with patch.object(worker,'resolve',return_value=({}, {}, {})):
            result=worker.retry_pending(11,120)
        self.assertEqual(result['retried_discovery_identities'],1)
        self.assertEqual([c['packages'] for c in calls if c['action']=='discovery-retry-submit'],[['com.example.first'],['com.example.second']])

    plan={'snapshot':'2026-12-02_123456789','pages':80}
    package='com.example.game'
    def setUp(self):
        self.calls=[];self.clock=0
    def rpc(self,payload,timeout):
        self.calls.append(payload)
        action=payload['action']
        if action=='discovery-pages-current':return {'pages':[]}
        if action=='discovery-page':return {'processed':0,'total':1}
        if action=='discovery-known':return {'packages':[]}
        if action=='discovery-submit':return {'processed':1}
        self.fail('Unexpected operation '+action)
    def worker(self):
        return PlayDiscovery(1,self.rpc,clock=lambda:self.clock,sleep=lambda n:setattr(self,'clock',self.clock+n))
    def not_found_body(self):
        return json.dumps([['wrb.fr','Ws7gDc',None,None,None,[5],self.package]]).encode()
    def test_explicit_not_found_is_skipped_through_real_fetch_and_parser(self):
        with patch('catalog_pipeline.discovery.sitemap',return_value=([self.package],{})),patch('catalog_pipeline.worker.urlopen',side_effect=lambda *a,**k:io.BytesIO(self.not_found_body())) as network:
            self.assertEqual(self.worker().run_page(self.plan,0,200)['processed'],1)
        from catalog_pipeline.play_availability import REGIONS
        self.assertEqual(network.call_count,len(REGIONS))
        submitted=next(p for p in self.calls if p['action']=='discovery-submit')
        self.assertEqual(submitted['records'],{})
        self.assertEqual(submitted['excluded'][self.package]['availability'],'excluded')
        self.assertEqual(submitted['excluded'][self.package]['evidence'],'play_rpc_not_found')
    def test_saved_game_not_found_still_preserves_availability(self):
        with patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(self.not_found_body())):
            records,errors=fetch_play([self.package], timeout=0.5)
        self.assertEqual(records,{})
        self.assertEqual(errors[self.package]['code'],'play_country_unconfirmed')
        self.assertEqual(set(errors[self.package]['country_availability']['markets']),{'US'})
    def test_missing_response_is_not_treated_as_explicit_not_found(self):
        with patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(b'[]')):
            records,errors=fetch_play([self.package],discovery=True)
        self.assertEqual(records,{})
        self.assertIn(self.package,errors)
    def test_completed_page_does_not_redownload_or_refetch(self):
        worker=PlayDiscovery(1,lambda *a:{'pages':[{'page':0,'processed':39,'total':39}]})
        with patch('catalog_pipeline.discovery.sitemap') as sitemap:
            self.assertEqual(worker.run_page(self.plan,0,10**20),{'page':0,'processed':39})
            sitemap.assert_not_called()
    def test_transport_failure_retries_before_submission(self):
        outcome={self.package:{'availability':'removed','evidence':'play_rpc_not_found'}}
        with patch('catalog_pipeline.discovery.sitemap',return_value=([self.package],{})),patch('catalog_pipeline.discovery.fetch_play',side_effect=[OSError('timeout'),(outcome,{})]) as fetch:
            self.assertEqual(self.worker().run_page(self.plan,0,200)['processed'],1)
        self.assertEqual(fetch.call_count,2)
        submitted=[p for p in self.calls if p['action']=='discovery-submit']
        self.assertEqual(len(submitted),1)
        self.assertEqual(submitted[0]['excluded'],outcome)
    def test_unresolved_never_marks_page_complete(self):
        with patch('catalog_pipeline.discovery.sitemap',return_value=([self.package],{})),patch('catalog_pipeline.discovery.fetch_play',side_effect=OSError('timeout')) as fetch:
            with self.assertRaises(PendingWork):self.worker().run_page(self.plan,0,200)
        self.assertEqual(fetch.call_count,3)
        self.assertNotIn('discovery-submit',[p['action'] for p in self.calls])

    def test_missing_category_is_retried_then_saved_as_deferred(self):
        outcome=({}, {self.package:{'code':'play_category_unavailable','checked_at':123}})
        with patch('catalog_pipeline.discovery.sitemap',return_value=([self.package],{})),patch('catalog_pipeline.discovery.fetch_play',return_value=outcome) as fetch:
            self.assertEqual(self.worker().run_page(self.plan,0,200)['processed'],1)
        self.assertEqual(fetch.call_count,3)
        submitted=next(p for p in self.calls if p['action']=='discovery-submit')
        self.assertEqual(submitted['records'],{})
        self.assertEqual(submitted['excluded'],{})
        self.assertEqual(submitted['deferred'],outcome[1])

    def test_missing_category_followed_by_outage_does_not_advance(self):
        missing=({}, {self.package:{'code':'play_category_unavailable','checked_at':123}})
        with patch('catalog_pipeline.discovery.sitemap',return_value=([self.package],{})),patch('catalog_pipeline.discovery.fetch_play',side_effect=[missing,OSError('offline'),OSError('offline')]):
            with self.assertRaises(PendingWork):self.worker().run_page(self.plan,0,200)
        self.assertNotIn('discovery-submit',[p['action'] for p in self.calls])

    def test_retry_queue_revisits_identity_without_sitemap_membership(self):
        calls=[]
        def rpc(payload,timeout):
            calls.append(payload)
            if payload['action']=='discovery-retry-current':
                return {'packages':[] if len(calls)>1 else [self.package]}
            if payload['action']=='discovery-retry-submit':return {'state':'committed','processed':1}
            self.fail(payload['action'])
        worker=PlayDiscovery(2,rpc,clock=lambda:0,sleep=lambda _:None,
                             fetch=lambda *a,**k:({self.package:{'availability':'excluded','evidence':'play_rpc_not_found'}},{}))
        with patch('catalog_pipeline.discovery.sitemap') as sitemap:
            self.assertEqual(worker.retry_pending(3,200),{'state':'drained','retried_discovery_identities':1})
            sitemap.assert_not_called()
        self.assertEqual(calls[1]['packages'],[self.package])
        self.assertEqual(calls[1]['deferred'],{})
    def test_retry_stops_at_deadline(self):
        def fetch(*a,**k):self.clock=80;return {},{self.package:'bad'}
        with patch('catalog_pipeline.discovery.sitemap',return_value=([self.package],{})),patch('catalog_pipeline.discovery.fetch_play',side_effect=fetch) as mocked:
            with self.assertRaises(PendingWork):self.worker().run_page(self.plan,0,100)
        self.assertEqual(mocked.call_count,1)
        self.assertNotIn('discovery-submit',[p['action'] for p in self.calls])
    def test_bad_saved_cursor_is_rejected(self):
        worker=PlayDiscovery(1,lambda *a:{'pages':[{'page':0,'processed':2,'total':1}]})
        with patch('catalog_pipeline.discovery.sitemap') as fetch:
            with self.assertRaises(ValueError):worker.run_page(self.plan,0,10**20)
            fetch.assert_not_called()
    def test_unrequested_observations_are_rejected(self):
        with patch('catalog_pipeline.discovery.sitemap',return_value=([self.package],{})),patch('catalog_pipeline.discovery.fetch_play',return_value=({'com.other.game':{}},{})):
            with self.assertRaises(ValueError):self.worker().run_page(self.plan,0,200)
        self.assertNotIn('discovery-submit',[p['action'] for p in self.calls])

class PlayDiscoveryBatchTests(unittest.TestCase):
    plan={'snapshot':'2026-12-02_123456789','pages':88105}
    def test_fifty_partition_pages_reuse_one_lookup(self):
        calls=[]
        def rpc(payload,timeout):
            calls.append(payload)
            return {'pages':[{'page':p,'processed':2,'total':2} for p in payload['pages']]}
        worker=PlayDiscovery(1,rpc,page_stride=60)
        with patch('catalog_pipeline.discovery.sitemap') as download:
            for page in range(4,4+50*60,60):worker.run_page(self.plan,page,10**20)
            download.assert_not_called()
        self.assertEqual(len(calls),1)
        self.assertEqual(calls[0]['pages'],list(range(4,3004,60)))
    def test_registration_known_lookup_skips_separate_rpc(self):
        calls=[];packages=['com.example.a','com.example.b']
        def rpc(payload,timeout):
            calls.append(payload)
            if payload['action']=='discovery-pages-current':return {'pages':[]}
            if payload['action']=='discovery-page':
                self.assertEqual(payload['packages'],packages)
                return {'processed':0,'total':2,'known_offset':0,'known':packages}
            if payload['action']=='discovery-submit':return {'processed':2}
            self.fail('Extra RPC '+payload['action'])
        worker=PlayDiscovery(1,rpc)
        with patch('catalog_pipeline.discovery.sitemap',return_value=(packages,{})),patch('catalog_pipeline.discovery.fetch_play') as fetch:
            worker.run_page(self.plan,4,10**20);fetch.assert_not_called()
        self.assertEqual(len(calls),3)
    def test_large_page_keeps_bounded_known_lookups(self):
        packages=[f'com.example.p{i:04}' for i in range(1001)];calls=[]
        def rpc(payload,timeout):
            calls.append(payload)
            if payload['action']=='discovery-pages-current':return {'pages':[]}
            if payload['action']=='discovery-page':
                self.assertNotIn('packages',payload);return {'processed':1000,'total':1001}
            if payload['action']=='discovery-known':return {'packages':payload['packages']}
            if payload['action']=='discovery-submit':return {'processed':1001}
        with patch('catalog_pipeline.discovery.sitemap',return_value=(packages,{})):
            PlayDiscovery(1,rpc).run_page(self.plan,0,10**20)
        lookups=[p for p in calls if p['action']=='discovery-known']
        self.assertEqual(lookups[0]['packages'],packages[1000:])
    def test_unrequested_or_duplicate_page_reply_rejected(self):
        for reply in [[{'page':100000,'processed':0,'total':1}],[{'page':0,'processed':0,'total':1}]*2]:
            with self.subTest(reply=reply):
                worker=PlayDiscovery(1,lambda *args:{'pages':reply})
                with self.assertRaises(ValueError):worker.run_page(self.plan,0,10**20)

class SitemapDeadlineTests(unittest.TestCase):
    def test_long_retry_after_does_not_sleep_past_deadline(self):
        error=HTTPError('https://example.com',503,'busy',{'Retry-After':'3600'},io.BytesIO())
        with patch('play_discovery.time.monotonic',return_value=0),patch('play_discovery.urlopen',side_effect=error),patch('play_discovery.time.sleep') as sleep:
            with self.assertRaises(TimeoutError):get('https://example.com',lambda r:None,deadline=90)
            sleep.assert_not_called()
    def test_socket_timeout_is_remaining_budget(self):
        with patch('play_discovery.time.monotonic',return_value=10),patch('play_discovery.urlopen') as request:
            request.return_value.__enter__.return_value=io.BytesIO(b'ok')
            self.assertEqual(get('https://example.com',lambda r:r.read(),deadline=15),b'ok')
        request.assert_called_once_with('https://example.com',timeout=5)

if __name__=="__main__":unittest.main()
