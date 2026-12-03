"""Optional public-build enrichment. Missing PICS values never erase catalog fields."""
import time
from .steam_fields import normalize

BUILD_FIELDS = ('version', 'size', 'updated_date', 'updated_source')


def build_fields(appid, data):
    if not isinstance(data, dict) or data.get('_missing_token'):
        return {}
    common = data.get('common')
    if not isinstance(common, dict) or str(common.get('type', '')).lower() != 'game':
        return {}
    record = normalize(appid, data)
    return {key: record[key] for key in BUILD_FIELDS if record and record.get(key) is not None}


class PublicBuilds:
    """Reuse one anonymous session per worker, with bounded network attempts."""
    def __init__(self):
        self.client = None
        self.retry_after = 0

    def fetch(self, appids, timeout=20):
        if not appids or len(appids)>50 or len(set(appids))!=len(appids) or any(type(i) is not int or not 1<=i<=2**32-1 for i in appids) or not 0<timeout<=30:
            raise ValueError('Invalid public build request bounds')
        if time.monotonic() < self.retry_after:
            return {}, 'temporarily_unavailable'
        # Imported only by the Steam worker; Play remains standard-library-only.
        from steam.client import SteamClient
        from steam.enums import EResult
        from gevent import Timeout
        try:
            with Timeout(timeout, OSError('Steam public build request timed out')):
                if self.client is None:
                    self.client = SteamClient()
                    if self.client.anonymous_login() != EResult.OK:
                        raise OSError('Steam anonymous session unavailable')
                response = self.client.get_product_info(apps=appids)
            apps = response.get('apps') if isinstance(response, dict) else None
            if not isinstance(apps, dict):
                raise ValueError('Invalid public build response')
            result = {}
            for appid in appids:
                fields = build_fields(appid, apps.get(appid, apps.get(str(appid))))
                if fields:
                    result[appid] = fields
            return result, None
        except (OSError, ValueError, RuntimeError):
            if self.client is not None:
                try:
                    with Timeout(1, OSError('Session cleanup timed out')):
                        self.client.disconnect()
                except (OSError, ValueError, RuntimeError):
                    pass
            self.client = None
            self.retry_after = time.monotonic()+60
            return {}, 'temporarily_unavailable'

class FreeStatus:
    """At most two supplemental requests, with one deadline and no queued backlog."""
    def __init__(self, fetch):
        from concurrent.futures import ThreadPoolExecutor
        self.fetch_one = fetch
        self.pool = ThreadPoolExecutor(max_workers=2, thread_name_prefix='steam-free-status')
        self.active = set()

    def fetch(self, appids, timeout=10):
        from concurrent.futures import wait, FIRST_COMPLETED
        if not appids or len(appids)>50 or len(set(appids))!=len(appids) or any(type(i) is not int or not 1<=i<=2**32-1 for i in appids) or not 0<timeout<=10:
            raise ValueError('Invalid free-status request bounds')
        deadline = time.monotonic()+timeout
        self.active = {future for future in self.active if not future.done()}
        pending, remaining, values = {}, iter(appids), {}
        exhausted = False
        while time.monotonic()<deadline:
            while len(self.active)<2 and not exhausted:
                appid = next(remaining, None)
                if appid is None:
                    exhausted = True
                    break
                future = self.pool.submit(self.fetch_one, appid, deadline)
                self.active.add(future);pending[future]=appid
            if not self.active:
                break
            completed, _ = wait(self.active, timeout=max(0,deadline-time.monotonic()), return_when=FIRST_COMPLETED)
            if not completed:
                break
            for future in completed:
                self.active.remove(future)
                appid = pending.pop(future, None)
                # A result from an earlier timed-out batch cannot mutate this observation.
                if appid is None:
                    continue
                try:value = future.result()
                except (OSError, ValueError, RuntimeError):continue
                if type(value) is bool:
                    values[appid] = value
            if exhausted and not pending:
                break
        # Running requests keep their slot; no next batch can exceed two total requests.
        return values

    def __enter__(self):
        return self

    def __exit__(self, exc_type, exc, traceback):
        self.close()

    def close(self):
        self.pool.shutdown(wait=False, cancel_futures=True)
