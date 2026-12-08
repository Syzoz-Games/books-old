"""Bounded HTTPS checkpoints; credentials never appear in URLs or redirects."""
import json
import ssh_transport
from http.client import HTTPException
from urllib.error import HTTPError, URLError
from urllib.request import Request, HTTPRedirectHandler, build_opener

URL = 'https://syzoz.com/chart/catalog-checkpoint.php'
MAX_BYTES = 6_004_096

class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

class CheckpointBusy(OSError):
    retry_jitter = True

class CheckpointCapacityBusy(CheckpointBusy):
    """Confirmed admission/queue wait, not a failed provider observation."""

class CheckpointLeaseSuperseded(RuntimeError):
    """The authenticated host confirms another owner now holds this batch."""


def request(data, token, timeout, *, url=None):
    wire = json.dumps({'token': token, 'request': data}, ensure_ascii=False,
                      separators=(',', ':'), allow_nan=False).encode()
    if len(wire) > MAX_BYTES:
        raise ValueError('Catalog checkpoint payload exceeds limit')
    req = Request(URL if url is None else url, data=wire, headers={'Content-Type': 'application/json',
                  'Accept': 'application/json', 'User-Agent': 'SyzozCatalogWorker/2'})
    try:
        with build_opener(NoRedirect()).open(req, timeout=timeout) as response:
            body = response.read(MAX_BYTES + 1)
            content_type = response.headers.get_content_type()
            origin_marker = response.headers.get('X-Syzoz-Checkpoint')
    except HTTPError as error:
        code = error.code
        content_type = error.headers.get_content_type() if error.headers else 'unknown'
        if code == 409:
            try:
                superseded = (content_type == 'application/json' and
                              error.headers.get('X-Syzoz-Checkpoint') == '2' and
                              json.loads(error.read(4097)) == {'error':'Checkpoint lease superseded'})
            except (ValueError, OSError, HTTPException):
                superseded = False
            finally:
                error.close()
            if superseded:raise CheckpointLeaseSuperseded('Checkpoint lease superseded') from None
            raise RuntimeError('Catalog checkpoint rejected request (HTTP 409)') from None
        # Never print a response body: an upstream error could reflect secrets.
        upstream_forbidden = code == 403 and content_type in ('text/html', 'application/json') and error.headers.get('X-Syzoz-Checkpoint') != '2'
        if upstream_forbidden and content_type == 'application/json':
            # Retain compatibility with an older origin that lacks the marker.
            # Its exact authentication rejection must remain a hard failure.
            try:
                upstream_forbidden = json.loads(error.read(4097)) != {'error': 'Forbidden'}
            except (ValueError, OSError, HTTPException):
                pass
        capacity_busy = False
        if code == 503 and content_type == 'application/json':
            try:
                capacity_busy = json.loads(error.read(4097)) == {'error': 'Checkpoint busy'}
            except (ValueError, OSError, HTTPException):
                pass
        error.close()
        if capacity_busy:
            raise CheckpointCapacityBusy('Catalog writer slot busy; retry identical request') from None
        if upstream_forbidden:
            if url is None and ssh_transport.enabled():
                print(json.dumps({'phase':'checkpoint_transport_fallback','action':data.get('action'),'transport':'restricted_ssh'}),flush=True)
                return ssh_transport.request(data,token,timeout,protocol='catalog-database-v2')
            # Retry the identical endpoint and credentials within the existing
            # budget. Never redirect or weaken the origin's authentication.
            raise CheckpointBusy('Unmarked upstream HTTP 403; retry identical checkpoint') from None
        if code in (429, 503):
            raise CheckpointBusy('Catalog checkpoint capacity busy; retry identical request') from None
        if code in (400, 401, 403, 413, 422) or 300 <= code < 400:
            raise RuntimeError('Catalog checkpoint rejected request (HTTP %d, %s)' % (code, content_type)) from None
        raise OSError('Catalog checkpoint unavailable (HTTP %d)' % code) from None
    except (URLError, HTTPException, TimeoutError):
        raise OSError('Catalog checkpoint connection interrupted') from None
    if len(body) > MAX_BYTES:
        raise OSError('Catalog checkpoint response exceeds limit')
    # Some host protection challenges return HTTP 200. They are not origin
    # receipts: replay the identical authenticated request over the existing
    # restricted transport, never execute challenge scripts or accept HTML.
    if content_type == 'text/html' and origin_marker != '2':
        if url is None and ssh_transport.enabled():
            print(json.dumps({'phase':'checkpoint_transport_fallback','action':data.get('action'),
                              'transport':'restricted_ssh','reason':'upstream_html'}),flush=True)
            return ssh_transport.request(data,token,timeout,protocol='catalog-database-v2')
        raise CheckpointBusy('Upstream HTML challenge instead of checkpoint JSON; retry identical request')
    try:
        result = json.loads(body)
    except (ValueError, UnicodeError):
        raise OSError('Catalog checkpoint returned invalid JSON') from None
    if not isinstance(result, dict) or 'error' in result:
        raise RuntimeError('Catalog checkpoint returned an application error')
    return result
