import json
import unittest
import copy
import io
from pathlib import Path
from urllib.parse import parse_qs
from unittest.mock import patch
from catalog_pipeline.play import parse_release_response, request_body
from catalog_pipeline.worker import fetch_play as _fetch_play

# Storefront enrichment now runs only during new-game discovery.
def fetch_play(packages, **kwargs):
    return _fetch_play(packages, discovery=True, **kwargs)
from test_play_database_contract import fixture, response, PACKAGE as SYNTHETIC_PACKAGE, NOW

PACKAGE='com.bbc.heyduggeesandcastlebadgeapp'
FIXTURES=Path(__file__).parent/'tests/fixtures/play-release'

def wire(data, package=PACKAGE):
    return json.dumps([['wrb.fr','Ws7gDc',json.dumps(data),None,None,None,package]]).encode()


class ReleaseStorefrontTests(unittest.TestCase):
    def setUp(self):
        spy=patch('catalog_pipeline.worker.fetch_appstorespy_releases',return_value={})
        spy.start();self.addCleanup(spy.stop)
        markets=patch('catalog_pipeline.worker.PLAY_RELEASE_MARKETS',('GB',))
        markets.start();self.addCleanup(markets.stop)

    def test_actual_us_missing_but_gb_publishes_confirmed_release(self):
        self.assertEqual(parse_release_response((FIXTURES/'hey-duggee-us.json').read_bytes(),[PACKAGE]),{})
        release=parse_release_response((FIXTURES/'hey-duggee-gb.json').read_bytes(),[PACKAGE])[PACKAGE]
        self.assertEqual(release,{'release_ts':1469802789,'release_date':'Jul 29, 2016'})

    def test_single_market_not_found_is_deferred_not_removed(self):
        raw=json.dumps([['wrb.fr','Ws7gDc',None,None,None,[5],PACKAGE]]).encode()
        with patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(raw)):
            records,errors=_fetch_play([PACKAGE], timeout=0.5)
        self.assertEqual(records,{})
        self.assertEqual(errors[PACKAGE]['code'],'play_country_unconfirmed')
        self.assertEqual(set(errors[PACKAGE]['country_availability']['markets']),{'US'})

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
        self.assertEqual(fetch.call_args.kwargs['timeout'],5)
        calls=json.loads(parse_qs(fetch.call_args.args[0].data.decode())['f.req'][0])
        self.assertEqual(json.loads(calls[0][0][1])[2],[[11]])

    def test_alternate_failure_preserves_valid_us_data_and_fallback(self):
        us=self.us_listing()
        from catalog_pipeline.play import parse_response
        expected=parse_response(us,[PACKAGE],NOW)
        for alternate in (OSError('timeout'),io.BytesIO(b'not-json'),io.BytesIO(b'x'*1_000_001)):
            with patch('catalog_pipeline.worker.time.time',return_value=NOW),patch('catalog_pipeline.worker.time.monotonic',side_effect=[0,3]),patch('catalog_pipeline.worker.urlopen',side_effect=[io.BytesIO(us),alternate]):
                self.assertEqual(fetch_play([PACKAGE],timeout=12),expected)

    def test_budget_exhaustion_skips_alternate_request(self):
        for confirmed,clock in ((True,[0,29]),(False,[0,29])):
            with patch('catalog_pipeline.worker.time.monotonic',side_effect=clock),patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(self.us_listing(release=confirmed))) as fetch:
                records,_=fetch_play([PACKAGE],timeout=30)
            self.assertEqual(fetch.call_count,1)
            self.assertEqual('release_ts' in records[PACKAGE]['play'],confirmed)

    def test_alternate_checks_all_verified_listings_even_with_us_release(self):
        us=self.us_listing()+b'\n'+self.us_listing(SYNTHETIC_PACKAGE,release=True)
        with patch('catalog_pipeline.worker.time.monotonic',side_effect=[0,1]),patch('catalog_pipeline.worker.urlopen',side_effect=[io.BytesIO(us),io.BytesIO((FIXTURES/'hey-duggee-us.json').read_bytes())]) as fetch:
            records,_=fetch_play([PACKAGE,SYNTHETIC_PACKAGE])
        calls=json.loads(parse_qs(fetch.call_args.args[0].data.decode())['f.req'][0])[0]
        self.assertEqual([call[3] for call in calls],[PACKAGE,SYNTHETIC_PACKAGE]);self.assertEqual(fetch.call_count,2)
        self.assertIn('release_ts',records[SYNTHETIC_PACKAGE]['play'])
        self.assertIn('release_fallback_ts',records[PACKAGE]['play'])

    def test_actual_grau_regions_publish_different_release_dates(self):
        package='com.hsag.grau.brasil.carros.motos.rebaixados'
        self.assertEqual(parse_release_response((FIXTURES/'grau-us.json').read_bytes(),[package])[package]['release_date'],'Dec 3, 2026')
        self.assertEqual(parse_release_response((FIXTURES/'grau-br.json').read_bytes(),[package])[package]['release_date'],'Oct 25, 2026')
        self.assertEqual(parse_release_response((FIXTURES/'grau-gb.json').read_bytes(),[package]),{})

    def test_earlier_brazil_release_beats_confirmed_us_without_merging_metrics(self):
        package='com.hsag.grau.brasil.carros.motos.rebaixados'
        us=fixture();us[1][3]['12'][0][0]=package
        us[1][2][10]=['Dec 3, 2026',[1796307918,811000000]]
        br=[None,[None,None,[{'11':['Oct 25, 2026',[1792967973,74000000]]}],{'12':[[package]]}]]
        raw=response(us,package)
        with patch('catalog_pipeline.worker.PLAY_RELEASE_MARKETS',('GB','BR')),patch('catalog_pipeline.worker.time.monotonic',return_value=0),patch('catalog_pipeline.worker.urlopen',side_effect=[io.BytesIO(raw),io.BytesIO(wire(None,package)),io.BytesIO(wire(br,package))]):
            records,errors=fetch_play([package])
        self.assertFalse(errors)
        self.assertEqual(records[package]['play']['release_ts'],1792967973)
        self.assertEqual(records[package]['play']['release_date'],'Oct 25, 2026')
        self.assertEqual(records[package]['play']['install_count'],123)

    def test_later_regional_release_and_failed_market_preserve_earliest(self):
        us=self.us_listing(release=True)
        late=[None,[None,None,[{'11':['Dec 3, 2026',[1796307918]]}],{'12':[[PACKAGE]]}]]
        with patch('catalog_pipeline.worker.PLAY_RELEASE_MARKETS',('GB','BR')),patch('catalog_pipeline.worker.time.monotonic',return_value=0),patch('catalog_pipeline.worker.urlopen',side_effect=[io.BytesIO(us),io.BytesIO(wire(late)),OSError('offline')]):
            records,errors=fetch_play([PACKAGE])
        self.assertFalse(errors);self.assertEqual(records[PACKAGE]['play']['release_ts'],1577836800)

if __name__=='__main__':unittest.main()
