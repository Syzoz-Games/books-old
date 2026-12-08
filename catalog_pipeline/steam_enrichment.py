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


class _PublicBuildSession:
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

def _build_process(connection):
    """Keep the cooperative Steam library entirely outside the catalog process."""
    session = _PublicBuildSession()
    try:
        while True:
            appids, timeout = connection.recv()
            connection.send(session.fetch(appids, timeout))
    except (EOFError, BrokenPipeError):
        pass
    finally:
        connection.close()


class PublicBuilds:
    """Reusable child session with an OS-enforced deadline for blocking calls."""
    def __init__(self, target=None):
        import atexit
        self.process = self.connection = None
        self.target = target or _build_process
        self.retry_after = 0
        atexit.register(self.close)

    def close(self):
        if self.connection is not None:
            self.connection.close()
            self.connection = None
        if self.process is not None:
            if self.process.is_alive():
                self.process.kill()
            self.process.join(timeout=1)
            self.process.close()
            self.process = None

    def fetch(self, appids, timeout=20):
        if not appids or len(appids)>50 or len(set(appids))!=len(appids) or any(type(i) is not int or not 1<=i<=2**32-1 for i in appids) or not 0<timeout<=30:
            raise ValueError('Invalid public build request bounds')
        if time.monotonic() < self.retry_after:
            return {}, 'temporarily_unavailable'
        deadline = time.monotonic()+timeout
        try:
            if self.process is None:
                import multiprocessing
                context = multiprocessing.get_context('spawn')
                self.connection, child = context.Pipe()
                self.process = context.Process(target=self.target, args=(child,), daemon=True)
                self.process.start()
                child.close()
            self.connection.send((appids, timeout))
            if not self.connection.poll(max(0,deadline-time.monotonic())):
                raise TimeoutError('Steam library exceeded hard deadline')
            fields, failure = self.connection.recv()
            if not isinstance(fields, dict):
                raise ValueError('Invalid build process reply')
            return fields, failure
        except (OSError, EOFError, ValueError, RuntimeError):
            self.close()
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
                if self.accepts(value):
                    values[appid] = value
            if exhausted and not pending:
                break
        # Running requests keep their slot; no next batch can exceed two total requests.
        return values

    def accepts(self, value):
        return type(value) is bool

    def __enter__(self):
        return self

    def __exit__(self, exc_type, exc, traceback):
        self.close()

    def close(self):
        self.pool.shutdown(wait=False, cancel_futures=True)


class ListingStatus(FreeStatus):
    """Same bounded request pool; one response supplies mutable Store details and status."""
    def accepts(self, value):
        return valid_listing_status(value)


def valid_listing_status(value):
    if not isinstance(value, dict) or not value or set(value)-{'is_free','iap','price','coming_soon','release_ts','release_label','genres','categories','achievements'}:
        return False
    if any(key in value and type(value[key]) is not bool for key in ('is_free','iap','coming_soon')):
        return False
    if 'price' in value and (value.get('is_free') is not False or not isinstance(value['price'],str)
                            or not 0 < len(value['price'].strip()) <= 255
                            or any(ord(char)<32 or ord(char)==127 for char in value['price'])):
        return False
    if 'release_ts' in value and (type(value['release_ts']) is not int or not 0 < value['release_ts'] < 2**32):
        return False
    if 'release_label' in value and (not isinstance(value['release_label'],str) or len(value['release_label'])>200):
        return False
    if ('release_ts' in value or 'release_label' in value) and 'coming_soon' not in value:
        return False
    if 'achievements' in value and (type(value['achievements']) is not int or not 0 <= value['achievements'] < 2**32):
        return False
    for key in ('genres', 'categories'):
        if key in value and (not isinstance(value[key], list) or len(value[key]) > 1000 or any(
            not isinstance(label, str) or not label.strip() or len(label) > 700 for label in value[key]
        )):
            return False
    return True


def apply_listing_status(row, detail, value):
    # Boolean support preserves older callers/tests; production uses ListingStatus.
    if type(value) is bool:
        value = {'is_free':value}
    if not valid_listing_status(value):
        raise ValueError('Invalid supplemental listing observation')
    synthesized_free_price = row.get('is_free') is True and row.get('price') == '0'
    for key in ('is_free','iap','coming_soon','release_ts'):
        if key in value:
            row[key] = value[key]
    for key in ('is_free','release_ts','release_label','genres','categories','achievements'):
        if key in value:
            detail[key] = value[key]
    if value.get('is_free') is True:
        row['price'] = '0'
    elif 'price' in value:
        row['price'] = value['price']
    elif value.get('is_free') is False and synthesized_free_price:
        # The newly verified paid flag invalidates our synthetic free price.
        # Omission preserves the host's saved price; null would invent a clear.
        row.pop('price',None)
