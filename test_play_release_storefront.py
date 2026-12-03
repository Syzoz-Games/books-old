import json
import unittest
import copy
import io
from pathlib import Path
from urllib.parse import parse_qs
from unittest.mock import patch
from catalog_pipeline.play import parse_release_response, request_body
from catalog_pipeline.worker import fetch_play
from test_play_database_contract import fixture, response, PACKAGE as SYNTHETIC_PACKAGE, NOW

PACKAGE='com.bbc.heyduggeesandcastlebadgeapp'
FIXTURES=Path(__file__).parent/'tests/fixtures/play-release'

def wire(data, package=PACKAGE):
    return json.dumps([['wrb.fr','Ws7gDc',json.dumps(data),None,None,None,package]]).encode()


class ReleaseStorefrontTests(unittest.TestCase):
    def test_actual_us_missing_but_gb_publishes_confirmed_release(self):
        self.assertEqual(parse_release_response((FIXTURES/'hey-duggee-us.json').read_bytes(),[PACKAGE]),{})
        release=parse_release_response((FIXTURES/'hey-duggee-gb.json').read_bytes(),[PACKAGE])[PACKAGE]
        self.assertEqual(release,{'release_ts':1469802789,'release_date':'Jul 29, 2016'})

    def test_single_market_not_found_is_deferred_not_removed(self):
        raw=json.dumps([['wrb.fr','Ws7gDc',None,None,None,[5],PACKAGE]]).encode()
        with patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(raw)):
            records,errors=fetch_play([PACKAGE])
        self.assertEqual(records,{})
        self.assertEqual(errors,{PACKAGE:{'code':'play_country_unconfirmed'}})

    def test_projection_requests_only_release_not_foreign_metrics(self):
        calls=json.loads(parse_qs(request_body([PACKAGE],fields=(11,)).decode())['f.req'][0])
        self.assertEqual(json.loads(calls[0][0][1])[2],[[11]])

    def test_sparse_projection_and_identity_checks(self):
        data=[None,[None,None,[{'11':['Jul 29, 2016',[1469802789]]}],{'12':[[PACKAGE]]}]]
        self.assertEqual(parse_release_response(wire(data),[PACKAGE])[PACKAGE]['release_date'],'Jul 29, 2016')
        data[1][3]['12'][0][0]='com.unrelated.game'
        self.assertEqual(parse_release_response(wire(data),[PACKAGE]),{})

    def test_absent_invalid_and_not_found_never_become_release(self):
        for release in (None,[],['today'],['bad',[True]],['bad',[-1]],['bad',['1469802789']]):
            values=[None]*11;values[10]=release
            data=[None,[None,None,values,{'12':[[PACKAGE]]}]]
            self.assertEqual(parse_release_response(wire(data),[PACKAGE]),{})
        self.assertEqual(parse_release_response(wire(None),[PACKAGE]),{})

    def test_duplicate_identity_is_not_merged(self):
        one=wire([None,[None,None,[],{'12':[[PACKAGE]]}]])
        with self.assertRaises(ValueError):parse_release_response(one+b'\n'+one,[PACKAGE])

    def us_listing(self,package=PACKAGE,release=False):
        data=fixture();data[1][3]['12'][0][0]=package
        if not release:data[1][2][10]=None
        return response(data,package)

    def test_shared_fetch_merges_only_release_fields_from_real_gb_projection(self):
        us=self.us_listing()
        from catalog_pipeline.play import parse_response
        expected=parse_response(us,[PACKAGE],NOW)[0][PACKAGE]
        with patch('catalog_pipeline.worker.time.time',return_value=NOW),patch('catalog_pipeline.worker.time.monotonic',side_effect=[0,3]),patch('catalog_pipeline.worker.urlopen',side_effect=[io.BytesIO(us),io.BytesIO((FIXTURES/'hey-duggee-gb.json').read_bytes())]) as fetch:
            records,errors=fetch_play([PACKAGE],timeout=12)
        changed=copy.deepcopy(expected)
        changed['play'].update(release_ts=1469802789,release_date='Jul 29, 2016')
        changed['play'].pop('release_fallback_ts')
        self.assertEqual(records,{PACKAGE:changed});self.assertEqual(errors,{})
        self.assertIn('gl=GB',fetch.call_args.args[0].full_url)
        self.assertEqual(fetch.call_args.kwargs['timeout'],8)
        calls=json.loads(parse_qs(fetch.call_args.args[0].data.decode())['f.req'][0])
        self.assertEqual(json.loads(calls[0][0][1])[2],[[11]])

    def test_alternate_failure_preserves_valid_us_data_and_fallback(self):
        us=self.us_listing()
        from catalog_pipeline.play import parse_response
        expected=parse_response(us,[PACKAGE],NOW)
        for alternate in (OSError('timeout'),io.BytesIO(b'not-json'),io.BytesIO(b'x'*1_000_001)):
            with patch('catalog_pipeline.worker.time.time',return_value=NOW),patch('catalog_pipeline.worker.time.monotonic',side_effect=[0,3]),patch('catalog_pipeline.worker.urlopen',side_effect=[io.BytesIO(us),alternate]):
                self.assertEqual(fetch_play([PACKAGE],timeout=12),expected)

    def test_confirmed_release_and_budget_exhaustion_skip_alternate_request(self):
        for confirmed,clock in ((True,[0,1]),(False,[0,29])):
            with patch('catalog_pipeline.worker.time.monotonic',side_effect=clock),patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(self.us_listing(release=confirmed))) as fetch:
                records,_=fetch_play([PACKAGE],timeout=30)
            self.assertEqual(fetch.call_count,1)
            self.assertEqual('release_ts' in records[PACKAGE]['play'],confirmed)

    def test_alternate_is_one_batch_only_for_missing_verified_listings(self):
        us=self.us_listing()+b'\n'+self.us_listing(SYNTHETIC_PACKAGE,release=True)
        with patch('catalog_pipeline.worker.time.monotonic',side_effect=[0,1]),patch('catalog_pipeline.worker.urlopen',side_effect=[io.BytesIO(us),io.BytesIO((FIXTURES/'hey-duggee-us.json').read_bytes())]) as fetch:
            records,_=fetch_play([PACKAGE,SYNTHETIC_PACKAGE])
        calls=json.loads(parse_qs(fetch.call_args.args[0].data.decode())['f.req'][0])[0]
        self.assertEqual([call[3] for call in calls],[PACKAGE]);self.assertEqual(fetch.call_count,2)
        self.assertIn('release_ts',records[SYNTHETIC_PACKAGE]['play'])
        self.assertIn('release_fallback_ts',records[PACKAGE]['play'])

if __name__=='__main__':unittest.main()
