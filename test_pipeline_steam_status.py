import copy
import io
import json
import time
import unittest
from unittest.mock import Mock, patch
from catalog_pipeline.steam import neutral_listing_issue, query_page, listing_record
from catalog_pipeline.steam_free import listing_status_fields, store_listing_status, store_free_status
from catalog_pipeline.steam_enrichment import ListingStatus, apply_listing_status
from catalog_pipeline.steam_worker import SteamWorker
from catalog_pipeline.steam_discovery import SteamDiscovery
from test_pipeline_steam import fixture


def document(coming=False, date='18 Apr, 2011', free=False):
    return {'10': {'success': True, 'data': {'steam_appid': 10, 'type': 'game',
            'is_free': free, 'release_date': {'coming_soon': coming, 'date': date}}}}


class SteamRealStatusCases(unittest.TestCase):
    def test_paid_price_replaces_synthetic_free_price_from_verified_overview(self):
        payload=document(free=False)
        payload['10']['data']['price_overview']={'currency':'USD','final':999,'final_formatted':'$9.99'}
        value=listing_status_fields(10,payload)
        row={'is_free':True,'price':'0'}
        apply_listing_status(row,{},value)
        self.assertIs(row['is_free'],False)
        self.assertEqual(row['price'],'$9.99')

    def test_paid_unknown_price_drops_only_synthetic_free_value(self):
        for overview in (None,{}, {'currency':'USD','final':True,'final_formatted':'$9.99'},
                         {'currency':'USD','final':999,'final_formatted':''}):
            payload=document();payload['10']['data']['price_overview']=overview
            value=listing_status_fields(10,payload)
            self.assertNotIn('price',value)
            row={'is_free':True,'price':'0'};apply_listing_status(row,{},value)
            self.assertNotIn('price',row)
            row={'is_free':False,'price':'$9.99'};apply_listing_status(row,{},value)
            self.assertEqual(row['price'],'$9.99')

    def test_free_transition_and_zero_price_paid_promotion_remain_distinct(self):
        row={'is_free':False,'price':'$9.99'}
        apply_listing_status(row,{},listing_status_fields(10,document(free=True)))
        self.assertIs(row['is_free'],True);self.assertEqual(row['price'],'0')
        payload=document();payload['10']['data']['price_overview']={'currency':'USD','final':0,'final_formatted':'$0.00'}
        apply_listing_status(row,{},listing_status_fields(10,payload))
        self.assertIs(row['is_free'],False);self.assertEqual(row['price'],'$0.00')

    def test_iap_mutations_use_complete_category_ids_and_reach_commerce_row(self):
        for categories,expected in (([],False),([{'id':2,'description':'Single-player'}],False),
                                    ([{'id':35,'description':'Localized feature name'}],True)):
            payload=document();payload['10']['data']['categories']=categories
            row={'iap':not expected};detail={}
            value=listing_status_fields(10,payload)
            apply_listing_status(row,detail,value)
            self.assertIs(row['iap'],expected)
            self.assertEqual(detail['categories'],[entry['description'] for entry in categories])

    def test_missing_or_partial_categories_do_not_clear_iap(self):
        for categories in (None,[{'description':'Single-player'}],[{'id':True,'description':'Unknown'}]):
            payload=document()
            if categories is not None:payload['10']['data']['categories']=categories
            value=listing_status_fields(10,payload)
            self.assertNotIn('iap',value)
            row={'iap':True};apply_listing_status(row,{},value)
            self.assertIs(row['iap'],True)

    def test_finished_scan_waits_for_existing_leases_before_exiting(self):
        clock=[0];calls=[];counts=iter([1,0])
        def rpc(request,timeout):
            calls.append(request['action'])
            return {'state':'drained'} if request['action']=='claim' else {'batches':{'leased':next(counts)}}
        worker=SteamWorker(1,rpc,clock=lambda:clock[0],sleep=lambda n:clock.__setitem__(0,clock[0]+n))
        result=worker.run(180)
        self.assertEqual(result['state'],'drained')
        self.assertEqual(calls,['claim','status','claim','status'])
        self.assertEqual(clock[0],30)

    def test_waiting_for_leases_keeps_slice_deadline(self):
        from catalog_pipeline.worker import BudgetExhausted
        clock=[0]
        def rpc(request,timeout):
            return {'state':'drained'} if request['action']=='claim' else {'batches':{'leased':1}}
        worker=SteamWorker(1,rpc,clock=lambda:clock[0],sleep=lambda n:clock.__setitem__(0,clock[0]+n))
        with self.assertRaises(BudgetExhausted):worker.run(120)
        self.assertEqual(clock[0],55)

    def test_mutable_details_refresh_even_with_known_free_and_release(self):
        payload=document();payload['10']['data'].update(genres=[{'description':'Adventure'}],
            categories=[{'description':'Single-player'}],achievements={'total':0})
        value=listing_status_fields(10,payload)
        source=Mock();source.fetch.return_value={10:value}
        worker=SteamWorker(1,lambda *a:None,free_status=source,clock=lambda:0)
        records={'steam:10':{'row':{'appid':10,'is_free':False,'coming_soon':False},
            'detail':{'appid':10,'genres':['Old'],'achievements':51}}}
        worker.enrich_records(records,100)
        source.fetch.assert_called_once()
        detail=records['steam:10']['detail']
        self.assertEqual(detail['genres'],['Adventure'])
        self.assertEqual(detail['categories'],['Single-player'])
        self.assertEqual(detail['achievements'],0)

    def test_optional_detail_unknowns_preserve_and_explicit_empty_replaces(self):
        for fields in ({}, {'genres':None,'achievements':{'total':True}},
                       {'genres':[{'description':''}],'achievements':{'total':-1}}):
            payload=document();payload['10']['data'].update(fields)
            value=listing_status_fields(10,payload)
            detail={'genres':['Adventure'],'achievements':51}
            apply_listing_status({},detail,value)
            self.assertEqual(detail['genres'],['Adventure'])
            self.assertEqual(detail['achievements'],51)
        payload=document();payload['10']['data']['genres']=[]
        detail={'genres':['Adventure']}
        apply_listing_status({},detail,listing_status_fields(10,payload))
        self.assertEqual(detail['genres'],[])

    def test_current_landscape_header_updates_preferred_card_and_preserves_unknown(self):
        item=fixture();item['assets'].update(header='new/header.jpg',
            asset_url_format='steam/apps/10/${FILENAME}?t=123')
        _,detail=listing_record(10,item,1800000000,{})
        self.assertEqual(detail['card_image'],detail['header_image'])
        self.assertTrue(detail['card_image'].endswith('/new/header.jpg?t=123'))
        for assets in ({}, {'header':None,'asset_url_format':'steam/apps/10/${FILENAME}'},
                       {'header':'../bad','asset_url_format':'steam/apps/10/${FILENAME}'}):
            item['assets']=assets
            _,detail=listing_record(10,item,1800000000,{})
            self.assertNotIn('card_image',detail)
            self.assertNotIn('header_image',detail)

    def test_live_query_end_omits_empty_items(self):
        document={'response':{'metadata':{'total_matching_records':203310,'start':203400,'count':0}}}
        with patch('catalog_pipeline.steam.urlopen',return_value=io.BytesIO(json.dumps(document).encode())):
            self.assertEqual(query_page(203400),([],203310))
        for metadata in ({'total_matching_records':203500,'start':203400,'count':0},
                         {'total_matching_records':203310,'start':203400},
                         {'total_matching_records':203310,'start':1,'count':0},
                         {'total_matching_records':203310,'start':203400,'count':False}):
            with patch('catalog_pipeline.steam.urlopen',return_value=io.BytesIO(json.dumps({'response':{'metadata':metadata}}).encode())):
                with self.assertRaises(ValueError):query_page(203400)

    def test_real_unavailable_sentinel_identity(self):
        raw={'item_type':0,'id':480,'success':15,'visible':False,'name':'','store_url_path':'app/0/','store_url_slug':'','appid':0}
        self.assertEqual(neutral_listing_issue(480, raw), {'code':'steam_listing_unavailable','source_result':15})
        for change in ({'id':481},{'appid':481},{'success':1},{'appid':False},{'success':False}):
            self.assertIsNone(neutral_listing_issue(480,{**raw,**change}))

    def test_free_and_released_status_from_one_response(self):
        payload=document()
        with patch('catalog_pipeline.steam_free.urllib.request.urlopen',return_value=io.BytesIO(json.dumps(payload).encode())) as fetch:
            value=store_listing_status(10)
        self.assertEqual(fetch.call_count,1)
        self.assertIs(value['is_free'],False)
        self.assertIs(value['coming_soon'],False)
        self.assertEqual(value['release_ts'],1303084800)
        self.assertEqual(value['release_label'],'18 Apr, 2011')

    def test_undated_upcoming_omits_date_instead_of_clearing(self):
        value=listing_status_fields(10,document(True,'Coming soon'))
        self.assertIs(value['coming_soon'],True)
        self.assertNotIn('release_ts',value)
        row={'appid':10,'release_ts':1303084800};detail={'appid':10,'release_ts':1303084800}
        apply_listing_status(row,detail,value)
        self.assertEqual(row['release_ts'],1303084800)
        self.assertEqual(detail['release_ts'],1303084800)
        self.assertIs(row['coming_soon'],True)

    def test_partial_missing_release_keeps_free_and_existing_release(self):
        source=document();del source['10']['data']['release_date']
        value=listing_status_fields(10,source)
        self.assertEqual(value,{'is_free':False})
        row={'appid':10,'coming_soon':True};detail={'appid':10}
        apply_listing_status(row,detail,value)
        self.assertIs(row['coming_soon'],True)

    def test_wrong_identity_or_failed_source_never_updates(self):
        for change in ({'steam_appid':11},{'steam_appid':True},{'type':'dlc'}):
            data=document();data['10']['data'].update(change)
            self.assertIsNone(listing_status_fields(10,data))
        data=document();data['10']['success']=False
        self.assertIsNone(listing_status_fields(10,data))
        with patch('catalog_pipeline.steam_free.urllib.request.urlopen',side_effect=OSError('offline')):
            self.assertIsNone(store_listing_status(10))

    def test_legacy_free_wrapper_remains_boolean(self):
        with patch('catalog_pipeline.steam_free.store_listing_status',return_value={'is_free':False,'coming_soon':False}):
            self.assertIs(store_free_status(10),False)

    def test_worker_supplements_release_even_when_free_is_known(self):
        source=Mock();source.fetch.return_value={10:listing_status_fields(10,document())}
        worker=SteamWorker(1,lambda *a:None,free_status=source,clock=lambda:0)
        rows={'steam:10':{'row':{'appid':10,'is_free':False},'detail':{'appid':10}}}
        result=worker.enrich_records(rows,100)
        source.fetch.assert_called_once()
        self.assertIs(result['steam:10']['row']['coming_soon'],False)
        self.assertEqual(result['steam:10']['detail']['release_ts'],1303084800)

    def test_discovery_supplement_reaches_both_documents(self):
        source=Mock();source.fetch.return_value={10:listing_status_fields(10,document())}
        resolver=SteamDiscovery(1,lambda *a:None,free_status=source,sleep=lambda _:None)
        item=fixture();del item['release']['is_coming_soon']
        with patch('catalog_pipeline.steam_discovery.fetch_items',return_value={10:item}):
            rows,details,_,_=resolver.resolve(['steam:10'],[],time.monotonic()+60)
        self.assertIs(rows['steam:10']['coming_soon'],False)
        self.assertEqual(details['steam:10']['release_label'],'18 Apr, 2011')

    def test_same_pool_validates_sparse_observations(self):
        with ListingStatus(lambda appid,deadline:{'is_free':False,'coming_soon':False}) as source:
            self.assertEqual(source.fetch([10],timeout=1),{10:{'is_free':False,'coming_soon':False}})
        with ListingStatus(lambda appid,deadline:{'release_ts':None}) as source:
            self.assertEqual(source.fetch([10],timeout=1),{})

if __name__=='__main__':unittest.main()
