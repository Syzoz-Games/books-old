"""Optional, identity-checked release dates from AppStoreSpy's public app pages.

One shared pool bounds requests across all Play lanes in a GitHub job. Provider
failures never fail a valid Play observation or turn an update into a release.
"""
from collections import OrderedDict
from concurrent.futures import ThreadPoolExecutor, wait
import datetime as dt
from html.parser import HTMLParser
from http.client import HTTPException
import json
import re
import threading
import time
from urllib.error import HTTPError
from urllib.request import Request, urlopen

from .play import PACKAGE

URL = 'https://appstorespy.com/android-google-play/{}-trends-revenue-statistics-downloads-ratings'
MAX_BODY = 2_000_000
# Shared by all 50 bulk lanes, not 50 extra connections per lane.
POOL = ThreadPoolExecutor(max_workers=50, thread_name_prefix='appstorespy')
LOCK = threading.Lock()
CACHE = OrderedDict()
COOLDOWN_UNTIL = 0.0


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


def parse_release(body, package, now=None):
    """Use only the requested app's released field, never updated/dateModified."""
    if len(body) > MAX_BODY:
        raise ValueError('AppStoreSpy page exceeds limit')
    page = PageData()
    page.feed(body.decode('utf-8'))
    if page.count != 1:
        raise ValueError('AppStoreSpy app data unavailable')
    app = json.loads(''.join(page.parts))['props']['pageProps']['data']['app']
    if not isinstance(app, dict) or app.get('id') != package:
        raise ValueError('AppStoreSpy package mismatch')
    value = app.get('released')
    if value is None:
        return None
    if not isinstance(value, str) or not re.fullmatch(
            r'\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2}))?', value):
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


def _lookup(package, deadline):
    global COOLDOWN_UNTIL
    with LOCK:
        now = time.monotonic()
        cached = CACHE.get(package)
        if cached and cached[0] > now:
            CACHE.move_to_end(package)
            return cached[1]
        if now >= deadline or now < COOLDOWN_UNTIL:
            return None
    request = Request(URL.format(package), headers={'User-Agent': 'Mozilla/5.0',
                                                  'Accept': 'text/html'})
    try:
        with urlopen(request, timeout=min(5, max(.1, deadline-time.monotonic()))) as response:
            result = parse_release(response.read(MAX_BODY+1), package)
    except HTTPError as error:
        error.close()
        if error.code in (403, 429):
            with LOCK:
                COOLDOWN_UNTIL = time.monotonic()+60
        if error.code != 404:
            return None
        result = None
    except (OSError, ValueError, TypeError, KeyError, OverflowError, HTTPException):
        return None
    with LOCK:
        CACHE[package] = (time.monotonic()+(21600 if result else 300), result)
        CACHE.move_to_end(package)
        while len(CACHE) > 4096:
            CACHE.popitem(last=False)
    return result


def fetch_releases(packages, *, deadline):
    if any(not isinstance(p, str) or len(p) > 250 or not PACKAGE.fullmatch(p) for p in packages):
        raise ValueError('Invalid package')
    # Leave time for the existing Play storefront fallbacks. Cancel queued work
    # when the batch budget expires; in-flight requests have a short timeout.
    deadline = min(deadline, time.monotonic()+12)
    if deadline <= time.monotonic():
        return {}
    futures = {POOL.submit(_lookup, p, deadline): p for p in dict.fromkeys(packages)}
    done, pending = wait(futures, timeout=max(0, deadline-time.monotonic()))
    for future in pending:
        future.cancel()
    return {futures[f]: result for f in done if (result := f.result()) is not None}
