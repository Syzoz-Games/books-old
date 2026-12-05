import copy
import json
from pathlib import Path
import unittest
from unittest.mock import patch

from catalog_pipeline.play_release_search import parse_observations, PlayReleaseSearch, REGIONS

PACKAGE = 'com.bbc.heyduggeesandcastlebadgeapp'
FIXTURES = Path(__file__).parent/'tests/fixtures/play-release'


def wire(values, fields=None, package=PACKAGE):
    data = [None, [None, None, values, {'12': [[package, 7]], '40': [[11]] if fields is None else fields}]]
    return json.dumps([['wrb.fr', 'Ws7gDc', json.dumps(data), None, None, None, PACKAGE]]).encode()


class ReleaseSearchTests(unittest.TestCase):
    def test_independent_spy_retry_does_not_depend_on_old_region_completion(self):
        from catalog_pipeline.appstorespy import ReleaseResults, outcome
        calls=[]
        checks=ReleaseResults({PACKAGE:outcome('retry','network')})
        self.spy.return_value=checks
        def rpc(payload,timeout):
            calls.append(copy.deepcopy(payload))
            if payload['action']=='release-current':
                return {'games':[{'package':PACKAGE}],'appstorespy_only':True} if len(calls)==1 else {'games':[]}
            return {'state':'committed','retry':1}
        fetch=unittest.mock.Mock(side_effect=AssertionError('Must not restart country scan'))
        result=PlayReleaseSearch(50,rpc,fetch,clock=lambda:0).run(30,500)
        self.assertEqual(result['state'],'drained')
        self.assertEqual(calls[1]['action'],'appstorespy-submit')
        self.assertEqual(calls[1]['results'][PACKAGE]['state'],'retry')
        fetch.assert_not_called()

    def setUp(self):
        delay=patch('catalog_pipeline.play_release_search.appstorespy_retry_delay',return_value=0)
        self.delay=delay.start()
        self.addCleanup(delay.stop)
        spy=patch('catalog_pipeline.play_release_search.fetch_appstorespy_releases',return_value={})
        self.spy=spy.start()
        self.addCleanup(spy.stop)

    def test_throttled_provider_waits_without_consuming_saved_candidates(self):
        from catalog_pipeline.worker import BudgetExhausted
        now=[0.0];sleeps=[]
        self.delay.return_value=900
        def sleep(seconds):sleeps.append(seconds);now[0]+=seconds
        rpc=unittest.mock.Mock(side_effect=AssertionError('Must not consume candidates during cooldown'))
        with self.assertRaises(BudgetExhausted):
            PlayReleaseSearch(51,rpc,clock=lambda:now[0],sleep=sleep).run(0,180)
        self.assertEqual(sleeps,[115])
        rpc.assert_not_called()

    def test_preferred_source_completes_existing_queue_without_advancing_region(self):
        self.spy.return_value={PACKAGE:{'release_ts':1541030400,'release_source':'appstorespy'}}
        fetch=unittest.mock.Mock(side_effect=AssertionError('Regions must not run'))
        result=self.search(101,fetch)['results'][PACKAGE]
        self.assertEqual(result,{'listing_revision':'v1','next_region':101,'release_ts':1541030400,'release_source':'appstorespy'})
        fetch.assert_not_called()

    def test_recorded_projection_distinguishes_empty_from_found(self):
        empty = parse_observations((FIXTURES/'hey-duggee-us.json').read_bytes(), [PACKAGE])
        found = parse_observations((FIXTURES/'hey-duggee-gb.json').read_bytes(), [PACKAGE])
        self.assertEqual(empty[PACKAGE]['state'], 'absent')
        self.assertEqual(found[PACKAGE]['state'], 'found')
        self.assertGreater(found[PACKAGE]['release_ts'], 0)

    def test_missing_invalid_wrong_identity_and_wrong_projection_never_count_as_absent(self):
        for body in [b'', b'[["di",1]]', wire([], fields=[[146]]), wire([], package='com.other.app'),
                     wire([{'11': ['bad', [False]]}]), wire(None), wire([{'unexpected': 'bad'}]), wire(['malformed'])]:
            with self.subTest(body=body):
                self.assertEqual(parse_observations(body, [PACKAGE]), {})
        reply = wire([])
        with self.assertRaises(ValueError):
            parse_observations(reply+b'\n'+reply, [PACKAGE])

    def test_country_not_found_is_date_absence_only(self):
        body = json.dumps([['wrb.fr', 'Ws7gDc', None, None, None, [5], PACKAGE]]).encode()
        self.assertEqual(parse_observations(body, [PACKAGE])[PACKAGE],
                         {'state': 'absent', 'evidence': 'play_rpc_not_found'})

    def test_all_published_regions_and_rest_of_world(self):
        self.assertEqual(len(REGIONS), 225)
        self.assertEqual(len(set(REGIONS)), len(REGIONS))
        self.assertTrue({'BR', 'AF', 'XK', 'EH', 'JP', 'US'} <= set(REGIONS))

    def search(self, start, fetch, records=None):
        calls = []
        def rpc(payload, timeout):
            calls.append(copy.deepcopy(payload))
            if payload['action'] == 'release-current':
                return {'games': records or [{'package': PACKAGE, 'listing_revision': 'v1'}], 'next_region': start} if len(calls) == 1 else {'games': []}
            return {'state': 'committed'}
        search = PlayReleaseSearch(47, rpc, fetch, clock=lambda: 0, sleep=lambda _: None)
        self.assertEqual(search.run(2, 500)['state'], 'drained')
        return [c for c in calls if c['action'] == 'release-submit'][0]

    def test_resume_from_late_country_and_stop_at_first_release(self):
        fetched = []
        def fetch(packages, region, timeout):
            fetched.append(region)
            return {p: {'state': 'found', 'release_ts': 1541107768} for p in packages}
        receipt = self.search(101, fetch)
        self.assertEqual(fetched, [REGIONS[101]])
        self.assertEqual(receipt['start_region'], 101)
        self.assertEqual(receipt['results'][PACKAGE], {'listing_revision': 'v1', 'next_region': 102, 'release_ts': 1541107768})

    def test_timeout_does_not_advance_or_exhaust_country_list(self):
        fetched = []
        def fetch(packages, region, timeout):
            fetched.append(region)
            raise TimeoutError()
        result = self.search(224, fetch)['results'][PACKAGE]
        self.assertEqual(fetched, [REGIONS[224]]*3)
        self.assertEqual(result, {'listing_revision': 'v1', 'next_region': 224, 'unavailable': True})

    def test_verified_empty_last_country_exhausts_search(self):
        result = self.search(224, lambda packages, region, timeout: {p: {'state': 'absent'} for p in packages})
        self.assertEqual(result['results'][PACKAGE], {'listing_revision': 'v1', 'next_region': 225})

    def test_partial_batch_preserves_per_game_progress(self):
        other = 'com.example.other'
        def fetch(packages, region, timeout):
            return {p: {'state': 'absent'} for p in packages if p == PACKAGE}
        result = self.search(5, fetch, [{'package': PACKAGE, 'listing_revision': 'v1'}, {'package': other, 'listing_revision': 'v1'}])['results']
        self.assertEqual(result[PACKAGE], {'listing_revision': 'v1', 'next_region': 13})
        self.assertEqual(result[other], {'listing_revision': 'v1', 'next_region': 5, 'unavailable': True})


if __name__ == '__main__':
    unittest.main()
