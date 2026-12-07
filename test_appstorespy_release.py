import copy
import datetime as dt
import io
import json
import time
import unittest
import threading
from concurrent.futures import ThreadPoolExecutor
from urllib.error import HTTPError
from unittest.mock import patch

from catalog_pipeline import appstorespy as spy
from catalog_pipeline.play import parse_response
from catalog_pipeline.worker import fetch_play
from test_play_database_contract import PACKAGE, NOW, fixture, response


def page(package=PACKAGE, released='2018-11-01T00:00:00+00:00', **fields):
    app = dict(id=package, released=released, updated='2026-12-04', **fields)
    return json.dumps({'status':'OK','data':[app]}).encode()


class AppStoreSpyTests(unittest.TestCase):
    def test_json_endpoint_request_and_omitted_identity(self):
        with patch.object(spy,'urlopen',return_value=io.BytesIO(b'{"status":"OK","data":[]}')) as network:
            result=spy.fetch_releases([PACKAGE],deadline=time.monotonic()+5)
        req=network.call_args.args[0]
        self.assertEqual(req.full_url,'https://appstorespy.com/v1/bar?v=1.1.10')
        self.assertEqual(req.get_method(),'POST')
        self.assertEqual(json.loads(req.data),{'id':[PACKAGE],'gl':'US'})
        self.assertEqual(result.outcomes[PACKAGE]['state'],'missing')

    def test_non_success_and_duplicate_json_are_not_missing(self):
        for payload in ({'status':'ERR','data':[]}, {'status':'OK','data':None},
                        {'status':'OK','data':[{'id':PACKAGE},{'id':PACKAGE}]}):
            with self.subTest(payload=payload), self.assertRaises(ValueError):
                spy.parse_release(json.dumps(payload).encode(),PACKAGE)

    def test_missing_and_transient_failures_have_distinct_durable_outcomes(self):
        for code,state,reason in ((404,'retry','http_404'),(403,'retry','http_403'),(429,'retry','http_429'),(500,'retry','http_500')):
            self.setUp()
            with patch.object(spy,'urlopen',side_effect=HTTPError(spy.URL,code,'error',{},None)):
                result=spy.fetch_releases([PACKAGE],deadline=time.monotonic()+5)
            self.assertEqual(result,{})
            self.assertEqual(result.outcomes[PACKAGE]['state'],state)
            self.assertEqual(result.outcomes[PACKAGE]['reason'],reason)
        self.setUp()
        with patch.object(spy,'urlopen',side_effect=TimeoutError()):
            result=spy.fetch_releases([PACKAGE],deadline=time.monotonic()+5)
        self.assertEqual(result.outcomes[PACKAGE]['reason'],'network')
        result=spy.fetch_releases([PACKAGE],deadline=time.monotonic()-1)
        self.assertEqual(result.outcomes[PACKAGE]['state'],'retry')
        self.assertEqual(result.outcomes[PACKAGE]['reason'],'budget')

    def test_retry_is_not_negative_cached_and_success_can_follow(self):
        with patch.object(spy,'urlopen',side_effect=TimeoutError()):
            first=spy.fetch_releases([PACKAGE],deadline=time.monotonic()+5)
        with patch.object(spy,'urlopen',return_value=io.BytesIO(page())):
            second=spy.fetch_releases([PACKAGE],deadline=time.monotonic()+5)
        self.assertEqual(first.outcomes[PACKAGE]['state'],'retry')
        self.assertEqual(second.outcomes[PACKAGE]['state'],'found')

    def test_bulk_worker_preserves_retry_evidence_alongside_google_fallback(self):
        result=spy.ReleaseResults({PACKAGE:spy.outcome('retry','budget')})
        with patch('catalog_pipeline.worker.fetch_appstorespy_releases',return_value=result),patch('catalog_pipeline.worker.PLAY_RELEASE_MARKETS',()),patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(response(fixture()))):
            records,errors=fetch_play([PACKAGE],discovery=True)
        self.assertFalse(errors)
        self.assertEqual(records[PACKAGE]['play']['appstorespy_check'],result.outcomes[PACKAGE])
        self.assertIn('release_ts',records[PACKAGE]['play'])

    def setUp(self):
        with spy.LOCK:
            spy.CACHE.clear()
            spy.COOLDOWN_UNTIL = 0
            spy.BACKOFF_SECONDS = 0

    def test_http_200_page_rate_limit_opens_circuit_without_retry_storm(self):
        body=json.dumps({'status':'LIMIT','message':'Too Many Requests'}).encode()
        with patch.object(spy,'urlopen',return_value=io.BytesIO(body)) as network:
            result=spy.fetch_releases([PACKAGE,'com.other.game'],deadline=time.monotonic()+30,priority=True)
        self.assertEqual(result.outcomes[PACKAGE]['reason'],'http_429')
        self.assertEqual(result.outcomes['com.other.game']['reason'],'cooldown')
        self.assertEqual(network.call_count,1)
        self.assertGreater(spy.retry_delay(),55)
        self.assertNotIn(PACKAGE,spy.CACHE)

    def test_repeated_throttles_increase_backoff_and_valid_response_resets(self):
        for expected in (60,120,240,480,900,900):
            spy._pause_provider()
            self.assertEqual(spy.BACKOFF_SECONDS,expected)
        with spy.LOCK:spy.COOLDOWN_UNTIL=0
        with patch.object(spy,'urlopen',return_value=io.BytesIO(page())):
            result=spy.fetch_releases([PACKAGE],deadline=time.monotonic()+5)
        self.assertTrue(result)
        self.assertEqual(spy.BACKOFF_SECONDS,0)

    def test_http_retry_after_is_respected(self):
        with patch.object(spy,'urlopen',side_effect=HTTPError(spy.URL,429,'rate limit',{'Retry-After':'3600'},None)):
            result=spy.fetch_releases([PACKAGE],deadline=time.monotonic()+5)
        self.assertEqual(result.outcomes[PACKAGE]['reason'],'http_429')
        self.assertGreater(spy.retry_delay(),3595)

    def test_many_lanes_never_exceed_provider_budget(self):
        lock = threading.Lock()
        activity = {'active': 0, 'peak': 0, 'calls': 0}
        def request(req, timeout):
            package = json.loads(req.data)['id'][0]
            with lock:
                activity['active'] += 1
                activity['calls'] += 1
                activity['peak'] = max(activity['peak'], activity['active'])
            time.sleep(.015)
            with lock: activity['active'] -= 1
            return io.BytesIO(page(package))
        with patch.object(spy, 'urlopen', side_effect=request), ThreadPoolExecutor(max_workers=20) as callers:
            futures = [callers.submit(spy.fetch_releases, ['com.test.game'+str(i)], deadline=time.monotonic()+5) for i in range(20)]
            results = [f.result() for f in futures]
        self.assertEqual(activity['calls'], 20)
        self.assertLessEqual(activity['peak'], spy.CONCURRENCY)
        self.assertTrue(all(len(r)==1 for r in results))
        self.assertFalse(spy.INFLIGHT)

    def test_same_identity_joins_one_request(self):
        entered, release = threading.Event(), threading.Event()
        def request(*args, **kwargs):
            entered.set()
            self.assertTrue(release.wait(2))
            return io.BytesIO(page())
        with patch.object(spy, 'urlopen', side_effect=request) as network, ThreadPoolExecutor(max_workers=8) as callers:
            first=callers.submit(spy.fetch_releases,[PACKAGE],deadline=time.monotonic()+5)
            self.assertTrue(entered.wait(1))
            others=[callers.submit(spy.fetch_releases,[PACKAGE],deadline=time.monotonic()+5) for _ in range(7)]
            time.sleep(.03)
            release.set()
            self.assertTrue(first.result())
            self.assertTrue(all(f.result() for f in others))
        self.assertEqual(network.call_count,1)

    def test_expired_wait_does_not_queue_late_http_requests(self):
        entered, release = threading.Event(), threading.Event()
        def request(req, timeout):
            entered.set()
            release.wait(2)
            package=json.loads(req.data)['id'][0]
            return io.BytesIO(page(package))
        with patch.object(spy,'urlopen',side_effect=request) as network, ThreadPoolExecutor(max_workers=1) as callers:
            active=callers.submit(spy.fetch_releases,['com.test.a'],deadline=time.monotonic()+3)
            self.assertTrue(entered.wait(1))
            time.sleep(.02)
            missed=spy.fetch_releases(['com.test.never'],deadline=time.monotonic()+.03)
            self.assertEqual(missed.outcomes['com.test.never']['reason'],'budget')
            release.set()
            active.result()
            time.sleep(.03)
        self.assertEqual(network.call_count,1)

    def test_priority_retries_transient_but_not_404(self):
        with patch.object(spy,'urlopen',side_effect=[HTTPError(spy.URL,502,'bad gateway',{},None),io.BytesIO(page())]) as network, patch.object(spy.random,'uniform',return_value=0):
            result=spy.fetch_releases([PACKAGE],deadline=time.monotonic()+30,priority=True)
        self.assertEqual(result.outcomes[PACKAGE]['state'],'found')
        self.assertEqual(network.call_count,2)
        self.setUp()
        with patch.object(spy,'urlopen',side_effect=HTTPError(spy.URL,404,'not found',{},None)) as network:
            result=spy.fetch_releases([PACKAGE],deadline=time.monotonic()+30,priority=True)
        self.assertEqual(result.outcomes[PACKAGE]['state'],'retry')
        self.assertEqual(network.call_count,1)
        self.assertEqual(spy.PRIORITY_WAITERS,0)

    def test_actual_trial_and_beta_values(self):
        for package, value, expected in (
            ('com.mojang.minecrafttrialpe', '2018-11-01T00:00:00+00:00', '2018-11-01'),
            ('com.aim.racing.motocross', '2026-02-18T14:49:32+00:00', '2026-02-18'),
        ):
            found = spy.parse_release(page(package, value), package, now=1796500000)
            self.assertEqual(found['release_date'], expected)
            self.assertEqual(found['release_source'], 'appstorespy')
            self.assertEqual(dt.datetime.fromtimestamp(found['release_ts'], dt.timezone.utc).date().isoformat(), expected)

    def test_only_released_for_matching_package_not_update_or_jsonld(self):
        self.assertIsNone(spy.parse_release(page(released=None), PACKAGE))
        self.assertIsNone(spy.parse_release(page(released=None, datePublished='2010-01-01'), PACKAGE))
        with self.assertRaises(ValueError):
            spy.parse_release(page('com.other.game'), PACKAGE)
        with self.assertRaises(ValueError):
            spy.parse_release(b'<script type="application/ld+json">{"datePublished":"2010-01-01"}</script>', PACKAGE)

    def test_invalid_future_dates_and_ambiguous_page_rejected(self):
        for value in ('tomorrow', '2026-02-30', '2999-01-01', True, 123, '', '2020-01-01T24:00:00'):
            with self.subTest(value=value), self.assertRaises(ValueError):
                spy.parse_release(page(released=value), PACKAGE, now=1796500000)
        with self.assertRaises(ValueError):
            spy.parse_release(page()+page(), PACKAGE)
        with self.assertRaises(ValueError):
            spy.parse_release(b'x'*(spy.MAX_BODY+1), PACKAGE)

    def test_timezone_less_provider_dates_preserve_calendar_day(self):
        for value in ('2022-03-04T00:00:00', '2022-03-04T12:34:56.123456', '2022-03-04'):
            result=spy.parse_release(page(released=value),PACKAGE)
            self.assertEqual(result['release_date'],'2022-03-04')
            self.assertEqual(dt.datetime.fromtimestamp(result['release_ts'],dt.timezone.utc).date().isoformat(),'2022-03-04')

    def test_calendar_day_not_shifted_by_offset(self):
        found=spy.parse_release(page(released='2018-11-01T00:30:00+02:00'), PACKAGE)
        self.assertEqual(found['release_ts'], 1541030400)

    def test_lookup_cache_and_pool_return_only_dates(self):
        with patch.object(spy,'urlopen',return_value=io.BytesIO(page())) as network:
            first=spy.fetch_releases([PACKAGE],deadline=time.monotonic()+5)
            second=spy.fetch_releases([PACKAGE],deadline=time.monotonic()+5)
        self.assertEqual(first,second)
        self.assertEqual(network.call_count,1)
        self.assertEqual(first[PACKAGE]['release_source'],'appstorespy')

    def test_optional_http_and_parse_failures_allow_fallback(self):
        for error in (404,403,429,500):
            self.setUp()
            with patch.object(spy,'urlopen',side_effect=HTTPError(spy.URL,error,'provider error',{},None)):
                self.assertEqual(spy.fetch_releases([PACKAGE],deadline=time.monotonic()+5),{})
        self.setUp()
        for body in (b'<html>Sign in</html>',page('com.other.game'),b'bad json'):
            with patch.object(spy,'urlopen',return_value=io.BytesIO(body)):
                self.assertEqual(spy.fetch_releases([PACKAGE],deadline=time.monotonic()+5),{})

    def test_rate_limit_cooldown_does_not_block_google_fallback(self):
        with patch.object(spy,'urlopen',side_effect=HTTPError(spy.URL,429,'rate limited',{},None)) as network:
            self.assertEqual(spy.fetch_releases([PACKAGE],deadline=time.monotonic()+5),{})
            self.assertEqual(spy.fetch_releases(['com.other.game'],deadline=time.monotonic()+5),{})
        self.assertEqual(network.call_count,1)

    def test_expired_budget_and_invalid_identity_make_no_request(self):
        with patch.object(spy,'urlopen') as network:
            self.assertEqual(spy.fetch_releases([PACKAGE],deadline=time.monotonic()-1),{})
            with self.assertRaises(ValueError):
                spy.fetch_releases(['../../other'],deadline=time.monotonic()+1)
        network.assert_not_called()

    def test_spy_priority_for_new_games_without_metric_changes(self):
        raw=response(fixture())
        for discovery in (True,):
            # Priority is by source, even if Play happens to give an earlier date.
            for date in ('2018-11-01','2021-01-01'):
                release=spy.parse_release(page(released=date),PACKAGE)
                expected=parse_response(raw,[PACKAGE],NOW,discovery=discovery)[0][PACKAGE]
                expected=copy.deepcopy(expected)
                expected['play'].update(release)
                expected['play'].pop('release_fallback_ts',None)
                with patch('catalog_pipeline.worker.time.time',return_value=NOW), \
                     patch('catalog_pipeline.worker.fetch_appstorespy_releases',return_value={PACKAGE:release}), \
                     patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(raw)) as network:
                    records,errors=fetch_play([PACKAGE],discovery=discovery)
                self.assertFalse(errors)
                self.assertEqual(records[PACKAGE],expected)
                self.assertEqual(network.call_count,1)  # No region lookups after success.

    def test_missing_spy_keeps_existing_storefront_and_update_fallbacks(self):
        for released in (True,False):
            data=fixture()
            if not released:data[1][2][10]=None
            raw=response(data)
            expected=parse_response(raw,[PACKAGE],NOW)
            with patch('catalog_pipeline.worker.time.time',return_value=NOW), \
                 patch('catalog_pipeline.worker.fetch_appstorespy_releases',return_value={}), \
                 patch('catalog_pipeline.worker.PLAY_RELEASE_MARKETS',()), \
                 patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(raw)):
                self.assertEqual(fetch_play([PACKAGE],discovery=True),expected)


if __name__=='__main__':
    unittest.main()
