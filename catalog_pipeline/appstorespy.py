"""Optional, identity-checked release dates from AppStoreSpy's public app pages.

One shared pool bounds requests across all Play lanes in a GitHub job. Provider
failures never fail a valid Play observation or turn an update into a release.
"""
from collections import OrderedDict
from concurrent.futures import ThreadPoolExecutor, wait, FIRST_COMPLETED
import datetime as dt
from email.utils import parsedate_to_datetime
from html.parser import HTMLParser
from http.client import HTTPException
import json
import os
import re
import random
import threading
import time
from urllib.error import HTTPError
from urllib.request import Request, urlopen

from .play import PACKAGE

URL = 'https://appstorespy.com/android-google-play/{}-trends-revenue-statistics-downloads-ratings'
MAX_BODY = 2_000_000
# Ordinary catalog jobs default to one request; release-only jobs configure five.
# Only admitted requests enter this executor; its internal queue never receives
# thousands of short-deadline tasks from the fifty Play lanes.
CONCURRENCY = int(os.environ.get('APPSTORESPY_CONCURRENCY', '1'))
BACKOFF_MIN = int(os.environ.get('APPSTORESPY_BACKOFF_MIN', '60'))
BACKOFF_MAX = int(os.environ.get('APPSTORESPY_BACKOFF_MAX', '900'))
if CONCURRENCY < 1 or not 1 <= BACKOFF_MIN <= BACKOFF_MAX:
    raise ValueError('Invalid AppStoreSpy concurrency/backoff configuration')
POOL = ThreadPoolExecutor(max_workers=CONCURRENCY, thread_name_prefix='appstorespy')
LOCK = threading.Lock()
CACHE = OrderedDict()
COOLDOWN_UNTIL = 0.0
BACKOFF_SECONDS = 0
INFLIGHT = {}
PRIORITY_WAITERS = 0
CONDITION = threading.Condition(LOCK)


class PageData(HTMLParser):
    def __init__(self):
        super().__init__()
        self.active = False
        self.parts = []
        self.count = 0

    def handle_starttag(self, tag, attrs):
        if tag == 'script' and dict(attrs).get('id') == '__NEXT_DATA__':
            self.count += 1
            self.active = True

    def handle_endtag(self, tag):
        if tag == 'script':
            self.active = False

    def handle_data(self, data):
        if self.active:
            self.parts.append(data)


class ProviderRateLimit(ValueError):
    """AppStoreSpy also reports throttling inside HTTP 200 page props."""


def retry_delay():
    with LOCK:
        return max(0.0, COOLDOWN_UNTIL-time.monotonic())


def _pause_provider(retry_after=None):
    global COOLDOWN_UNTIL, BACKOFF_SECONDS
    provider_delay = 0
    if retry_after:
        try:
            provider_delay = (float(retry_after) if str(retry_after).isdigit()
                              else parsedate_to_datetime(retry_after).timestamp()-time.time())
        except (TypeError, ValueError, OverflowError):
            pass
    with LOCK:
        BACKOFF_SECONDS = min(BACKOFF_MAX, max(BACKOFF_MIN, BACKOFF_SECONDS*2))
        COOLDOWN_UNTIL = max(COOLDOWN_UNTIL, time.monotonic()+max(BACKOFF_SECONDS,provider_delay))


def parse_release(body, package, now=None):
    """Use only the requested app's released field, never updated/dateModified."""
    if len(body) > MAX_BODY:
        raise ValueError('AppStoreSpy page exceeds limit')
    page = PageData()
    page.feed(body.decode('utf-8'))
    if page.count != 1:
        raise ValueError('AppStoreSpy app data unavailable')
    props = json.loads(''.join(page.parts))['props']['pageProps']
    error = props.get('error')
    if isinstance(error, dict) and error.get('code') == 'too-many-requests':
        raise ProviderRateLimit('AppStoreSpy page rate limit')
    if not isinstance(props.get('data'), dict):
        raise ValueError('AppStoreSpy app data unavailable')
    app = props['data']['app']
    if not isinstance(app, dict) or app.get('id') != package:
        raise ValueError('AppStoreSpy package mismatch')
    value = app.get('released')
    if value is None:
        return None
    if not isinstance(value, str) or not re.fullmatch(
            r'\d{4}-\d{2}-\d{2}(?:T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?)?', value):
        raise ValueError('Invalid AppStoreSpy release date')
    parsed = dt.datetime.fromisoformat(value.replace('Z', '+00:00'))
    if parsed.tzinfo is None:
        parsed = parsed.replace(tzinfo=dt.timezone.utc)
    # The displayed calendar day is authoritative over timezone conversion.
    day = dt.date.fromisoformat(value[:10])
    if parsed.astimezone(dt.timezone.utc).date() != day:
        parsed = dt.datetime.combine(day, dt.time(), dt.timezone.utc)
    stamp = int(parsed.timestamp())
    if not 0 < stamp <= (time.time() if now is None else now) + 300:
        raise ValueError('AppStoreSpy release date is in the future')
    return {'release_ts': stamp, 'release_date': day.isoformat(),
            'release_source': 'appstorespy'}


class ReleaseResults(dict):
    """Date mapping plus an explicit outcome for every requested identity."""
    def __init__(self, outcomes):
        self.outcomes = outcomes
        super().__init__((p, r['release']) for p, r in outcomes.items() if r['state'] == 'found')


def outcome(state, reason, release=None):
    result = {'state':state, 'reason':reason, 'checked_at':int(time.time())}
    if release is not None:result['release'] = release
    return result


def _lookup(package, deadline):
    global BACKOFF_SECONDS
    with LOCK:
        now = time.monotonic()
        cached = CACHE.get(package)
        if cached and cached[0] > now:
            CACHE.move_to_end(package)
            return cached[1]
        if now >= deadline:return outcome('retry', 'budget')
        if now < COOLDOWN_UNTIL:return outcome('retry', 'cooldown')
    request = Request(URL.format(package), headers={'User-Agent':'Mozilla/5.0', 'Accept':'text/html'})
    try:
        with urlopen(request, timeout=min(10, max(.1, deadline-time.monotonic()))) as response:
            release = parse_release(response.read(MAX_BODY+1), package)
        result = outcome('found', 'released', release) if release else outcome('missing', 'no_date')
    except HTTPError as error:
        code = error.code
        retry_after = error.headers.get('Retry-After') if error.headers else None
        error.close()
        if code in (403, 429):_pause_provider(retry_after)
        if code != 404:return outcome('retry', 'http_'+str(code))
        result = outcome('missing', 'not_found')
    except ProviderRateLimit:
        _pause_provider()
        return outcome('retry', 'http_429')
    except (OSError, HTTPException):
        return outcome('retry', 'network')
    except (ValueError, TypeError, KeyError, OverflowError) as error:
        print(json.dumps({'phase':'appstorespy_invalid_response','package':package,
                          'error_class':type(error).__name__,'error':str(error)[:160]}),flush=True)
        return outcome('retry', 'invalid_response')
    with LOCK:
        if time.monotonic() >= COOLDOWN_UNTIL:BACKOFF_SECONDS = 0
        CACHE[package] = (time.monotonic()+(21600 if result['state']=='found' else 300), result)
        CACHE.move_to_end(package)
        while len(CACHE)>4096:CACHE.popitem(last=False)
    return result


def _finished(package, future):
    with CONDITION:
        if INFLIGHT.get(package) is future:
            del INFLIGHT[package]
        CONDITION.notify_all()


def fetch_releases(packages, *, deadline, priority=False):
    """Bound admission, deduplicate in-flight identities and prioritize retries.

    Ordinary bulk calls have a 12-second optional budget. The release-only lane
    may use up to 60 seconds and retries transient outcomes once with jitter.
    Waiting for admission is not counted as a provider/network failure. Unstarted
    work remains an explicit budget retry, never a missing listing.
    """
    global PRIORITY_WAITERS
    if any(not isinstance(p,str) or len(p)>250 or not PACKAGE.fullmatch(p) for p in packages):
        raise ValueError('Invalid package')
    deadline = min(deadline, time.monotonic()+(60 if priority else 12))
    pending = list(dict.fromkeys(packages))
    results, futures, attempts, retry_at = {}, {}, {}, {}
    if priority:
        with CONDITION:PRIORITY_WAITERS += 1
    try:
        while pending or futures:
            now = time.monotonic()
            if now >= deadline:break
            with CONDITION:
                for package in list(pending):
                    cached = CACHE.get(package)
                    if cached and cached[0] > now:
                        results[package] = cached[1]
                        CACHE.move_to_end(package)
                        pending.remove(package)
                        continue
                    # Join existing work, never duplicate an HTTP request.
                    future = INFLIGHT.get(package)
                    if future is not None:
                        futures[future] = package
                        pending.remove(package)
                        continue
                    if now < COOLDOWN_UNTIL:
                        results[package] = outcome('retry', 'cooldown')
                        pending.remove(package)
                        continue
                    if retry_at.get(package,0)>now:continue
                    if (PRIORITY_WAITERS and not priority) or len(INFLIGHT)>=CONCURRENCY:continue
                    # Submit under the lock, then register the completion callback
                    # outside it: add_done_callback may execute synchronously.
                    future = POOL.submit(_lookup, package, deadline)
                    INFLIGHT[package] = future
                    futures[future] = package
                    attempts[package] = attempts.get(package,0)+1
                    pending.remove(package)
            for future, package in list(futures.items()):
                if not getattr(future, '_spy_callback', False):
                    future._spy_callback = True
                    future.add_done_callback(lambda f,p=package:_finished(p,f))
                if future.done():
                    value = future.result()
                    del futures[future]
                    if (priority and value['state']=='retry' and value['reason'] not in ('budget','cooldown','http_403','http_429')
                            and attempts.get(package,0)<2 and deadline-time.monotonic()>12):
                        pending.append(package)
                        retry_at[package] = time.monotonic()+random.uniform(1,3)
                    else:results[package] = value
            if pending or futures:
                if futures:wait(futures, timeout=min(.2,max(0,deadline-time.monotonic())),return_when=FIRST_COMPLETED)
                else:
                    with CONDITION:CONDITION.wait(timeout=min(.2,max(0,deadline-time.monotonic())))
        # An already-completed request must not be lost at the exact deadline.
        for future,package in futures.items():
            results[package] = future.result() if future.done() else outcome('retry','budget')
        for package in pending:results[package] = outcome('retry','budget')
        return ReleaseResults(results)
    finally:
        if priority:
            with CONDITION:
                PRIORITY_WAITERS -= 1
                CONDITION.notify_all()
