"""File-only copy of admin_mobile.py. No server credentials or upload path."""

import argparse

import base64

import gzip

import hashlib

import html

import http.client

import hmac

import json

import os

import re

import sys

import time

import threading

from concurrent.futures import ThreadPoolExecutor, as_completed, CancelledError

import urllib.error

import urllib.request

import xml.etree.ElementTree as ET

NS = 'http://www.sitemaps.org/schemas/sitemap/0.9'

INDEX = 'https://apkpure.net/sitemap.xml'

GAME = re.compile(r'https://apkpure\.net/apkpure-net-sitemaps/game_[a-z_]+(?:-\d+)?\.xml\Z')

PACKAGE = re.compile(r'[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+\Z')

DETAILS = 'https://tapi.pureapk.com/v3/batch_get_app_detail'

MAX_UPLOAD = 5_500_000

class SyncError(RuntimeError):
    def __init__(self, reason, source, status=None, challenge=False):
        super().__init__(reason)
        self.source, self.status, self.challenge = source, status, challenge

class WebsiteUnavailable(SyncError):
    """Temporary website transport or service failure; saved work remains pending."""

class WebsiteChallenge(WebsiteUnavailable):
    """The host still returned a browser challenge after the retry budget."""

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None

def compact(value):
    return json.dumps(value, ensure_ascii=False, separators=(',', ':'), allow_nan=False).encode('utf-8')

class Http:

    def __init__(self, seconds):
        self.deadline = time.monotonic() + seconds
        self.local = threading.local()

    def request(self, url, source, payload=None, credential=None, headers=None, maximum=8000000, reserve=0, timeout=45):
        remaining = self.deadline - time.monotonic()
        if remaining <= reserve + 1:
            raise SyncError('Time budget reached; saved checkpoints are retained', source)
        body = None if payload is None else payload if isinstance(payload, bytes) else compact(payload)
        if body is not None and source == 'website' and (len(body) > MAX_UPLOAD):
            raise SyncError('Upload exceeds the bounded website payload limit', source)
        request_headers = {'User-Agent': 'SyzozCatalogAdmin/1.0 (+https://syzoz.com/chart/)', 'Accept-Encoding': 'identity'}
        if body is not None:
            request_headers['Content-Type'] = 'application/json'
        if credential:
            request_headers['X-Catalog-Token'] = credential
        request_headers.update(headers or {})
        request = urllib.request.Request(url, body, request_headers)
        try:
            try:
                if not hasattr(self.local, 'opener'):
                    self.local.opener = urllib.request.build_opener(NoRedirect())
                response = self.local.opener.open(request, timeout=min(timeout, remaining - reserve))
            except urllib.error.HTTPError as error:
                response = error
            with response:
                status = response.status
                kind = response.headers.get('Content-Type', '')
                challenge = response.headers.get('cf-mitigated', '') == 'challenge'
                raw = response.read(maximum + 1)
            if len(raw) > maximum:
                raise SyncError('Response exceeds the bounded size limit', source, status)
            if status != 200:
                reason = f'{source} returned HTTP {status}'
                if source == 'website' and 'json' in kind.lower():
                    try:
                        message = json.loads(raw).get('error')
                        if isinstance(message, str):
                            reason += ': ' + re.sub('[\\x00-\\x1f\\x7f]', ' ', message)[:300]
                    except (ValueError, AttributeError):
                        pass
                error_type = WebsiteUnavailable if source == 'website' and (status in (408, 425, 429) or status >= 500) else SyncError
                raise error_type(reason, source, status, challenge)
            return raw
        except SyncError:
            raise
        except (OSError, TimeoutError, http.client.HTTPException) as error:
            cause = getattr(error, 'reason', error)
            detail = type(cause).__name__
            if isinstance(getattr(cause, 'errno', None), int):
                detail += f' errno={cause.errno}'
            error_type = WebsiteUnavailable if source == 'website' else SyncError
            raise error_type('HTTP transport failed: ' + detail, source) from None

def xml_document(raw, root_name):
    if not isinstance(raw, bytes) or re.search(br'<!DOCTYPE|<!ENTITY', raw, re.I):
        raise SyncError('Sitemap contains unsupported markup', 'apkpure.net')
    try:
        root = ET.fromstring(raw)
    except ET.ParseError:
        raise SyncError('APKPure did not return valid sitemap XML', 'apkpure.net') from None
    if root.tag != f'{{{NS}}}{root_name}':
        raise SyncError('Unexpected sitemap root or namespace', 'apkpure.net')
    tag = 'sitemap' if root_name == 'sitemapindex' else 'url'
    rows = root.findall(f'{{{NS}}}{tag}')
    if not rows or any(not row.findtext(f'{{{NS}}}loc', '').startswith('https://apkpure.net/') for row in rows):
        raise SyncError('Sitemap is empty or contains an unexpected host', 'apkpure.net')
    return root

def metadata_version(value):
    if type(value) is int or type(value) is float and float('-inf') < value < float('inf'):
        value = str(value)
    if not isinstance(value, str):
        return None
    try:
        value.encode('utf-8')
    except UnicodeError:
        return None
    return value[:200]

def metadata_detail(detail, package):
    if detail is None:
        return None
    if not isinstance(detail, dict) or detail.get('package_name', package) != package:
        raise SyncError('Metadata response does not match its requested package', 'tapi.pureapk.com')
    # Send exactly the existing record-date index fields; no unrelated binary/download blobs.
    fields = ('package_name', 'create_date', 'update_date', 'title', 'developer', 'version_name', 'description_short', 'icon_url')
    out = {key: detail[key] for key in fields if key in detail}
    if 'version_name' in out:
        out['version_name'] = metadata_version(out['version_name'])
    if isinstance(detail.get('asset'), dict) and 'size' in detail['asset']:
        out['asset'] = {'size': detail['asset']['size']}
    if isinstance(detail.get('icon'), dict) and isinstance(detail['icon'].get('thumbnail'), dict) and 'url' in detail['icon']['thumbnail']:
        out['icon'] = {'thumbnail': {'url': detail['icon']['thumbnail']['url']}}
    return out

def download_metadata(http, package):
    raw = http.request(DETAILS, 'tapi.pureapk.com', {'package_names': [package]}, headers={'Ual-Access-Businessid': 'projecta', 'Ual-Access-ProjectA': '{"device_info":{"os_ver":"33"}}'}, reserve=10)
    try:
        response = json.loads(raw)
    except ValueError:
        raise SyncError('Metadata API returned invalid JSON', 'tapi.pureapk.com') from None
    if not isinstance(response, dict) or type(response.get('retcode')) is not int or response['retcode'] != 0 or not isinstance(response.get('app_detail_map'), dict):
        code = response.get('retcode') if isinstance(response, dict) else None
        suffix = f' (retcode {code})' if type(code) is int else ''
        raise SyncError('Metadata API rejected an ordinary single-app request' + suffix, 'tapi.pureapk.com')
    detail = response['app_detail_map'].get(package)
    if isinstance(detail, dict) and detail.get('package_name', package) != package:
        returned = detail.get('package_name')
        if not isinstance(returned, str) or not PACKAGE.fullmatch(returned):
            raise SyncError('Invalid returned package identity', 'tapi.pureapk.com')
        return {'status': 'package_mismatch', 'requested_package': package,
                'returned_package': returned, 'provider_detail': metadata_detail(detail, returned)}
    return metadata_detail(detail, package)

def parse_play_metrics(body, packages, checked_at):
    """Only matching RPC identities and explicit not-found results are completed."""
    results = {}
    for line in body.splitlines():
        if not line.startswith(b'[['):
            continue
        for row in json.loads(line):
            if not isinstance(row, list) or len(row) < 7 or row[:2] != ['wrb.fr', 'Ws7gDc'] or row[6] not in packages:
                continue
            package = row[6]
            if package in results:
                raise ValueError('Duplicate Google Play response')
            if row[2] is None and row[5] == [5]:
                results[package] = {'play_status': 'unavailable', 'metrics_checked_at': checked_at}
                continue
            if not isinstance(row[2], str):
                continue
            try:
                data = json.loads(row[2])[1]
                if data[3]['12'][0][0] != package:
                    continue
                values = data[2]
                def field(number):
                    entry = values[number - 1] if len(values) >= number else None
                    tail = values[-1] if values else None
                    return entry if entry is not None else tail.get(str(number)) if isinstance(tail, dict) else None
                release, installs, scores = field(11), field(14), field(52)
                metrics = {'play_status': 'no_date', 'metrics_checked_at': checked_at}
                if release is not None:
                    stamp = release[1][0]
                    if type(stamp) is not int or not 1 <= stamp <= 253402300799:
                        continue
                    metrics.update(release_ts=stamp, play_status='ok')
                if isinstance(installs, list) and len(installs) >= 3 and type(installs[2]) is int and type(installs[1]) is int and 0 <= installs[1] <= installs[2] <= 9007199254740991:
                    metrics['installs'] = installs[2]
                if scores and scores[0] and len(scores[0]) > 1:
                    rating = scores[0][1]
                    if type(rating) in (int, float) and 0 < rating <= 5:
                        metrics['rating'] = rating
                results[package] = metrics
            except (ValueError, TypeError, IndexError, KeyError, AttributeError):
                continue
    return results

def fetch_play_metrics(http, packages):
    from urllib.parse import urlencode
    if not packages:
        return {}
    calls = [['Ws7gDc', json.dumps([None, None, [[11, 14, 52]], None, None, [[p, 7]]]), None, p] for p in packages]
    url = 'https://play.google.com/_/PlayStoreUi/data/batchexecute?rpcids=Ws7gDc&hl=en&gl=US&rt=c'
    payload = urlencode({'f.req': json.dumps([calls])}).encode()
    raw = http.request(url, 'play.google.com', payload, headers={'Content-Type': 'application/x-www-form-urlencoded'}, maximum=2_000_000, reserve=10, timeout=20)
    try:
        return parse_play_metrics(raw, packages, int(time.time()))
    except (ValueError, TypeError):
        raise SyncError('Google Play returned an invalid batch', 'play.google.com') from None

def attach_play_metrics(http, details):
    packages = [p for p, detail in details.items() if isinstance(detail, dict) and detail.get('status') != 'package_mismatch']
    try:
        results = fetch_play_metrics(http, packages)
    except SyncError:
        results = {}
    for package, metrics in results.items():
        details[package].update(metrics)
    print(json.dumps({'phase': 'play_metrics', 'requested': len(packages), 'received': len(results), 'release_dates': sum(r.get('release_ts') is not None for r in results.values())}), flush=True)

class SitemapBrowser:
    """One local browser session, restricted to APKPure's published game maps."""
    ENDPOINT = 'http://127.0.0.1:8191/v1'

    def __init__(self, http):
        self.http, self.session = http, None

    def command(self, payload):
        raw = self.http.request(self.ENDPOINT, 'flaresolverr', payload, maximum=32_000_000)
        try:
            result = json.loads(raw)
        except ValueError:
            raise SyncError('FlareSolverr returned invalid JSON', 'flaresolverr') from None
        if not isinstance(result, dict) or result.get('status') != 'ok':
            raise SyncError('FlareSolverr could not complete the sitemap request', 'flaresolverr')
        return result

    def fetch(self, url, root_name):
        if url != INDEX and not GAME.fullmatch(url):
            raise SyncError('Browser request is outside the APKPure sitemap allowlist', 'configuration')
        if not self.session:
            self.session = self.command({'cmd': 'sessions.create'}).get('session')
            if not isinstance(self.session, str) or not self.session:
                raise SyncError('FlareSolverr did not create a session', 'flaresolverr')
        remaining = self.http.deadline - time.monotonic()
        if remaining <= 12:
            raise SyncError('Time budget reached; saved checkpoints are retained', 'apkpure.net')
        result = self.command({'cmd': 'request.get', 'url': url, 'session': self.session,
                               'maxTimeout': int(min(35, remaining - 10) * 1000)})
        solution = result.get('solution') or {}
        if not isinstance(solution, dict) or solution.get('status') != 200:
            raise SyncError('Browser sitemap response was not HTTP 200', 'apkpure.net',
                            solution.get('status') if isinstance(solution, dict) else None)
        body = solution.get('response')
        if not isinstance(body, str):
            raise SyncError(f'Browser sitemap response is missing (type {type(body).__name__})', 'apkpure.net')
        body_bytes = len(body.encode('utf-8'))
        print(json.dumps({'phase': 'sitemap_response', 'document': root_name, 'response_bytes': body_bytes}), flush=True)
        if body_bytes > 24_000_000:
            raise SyncError(f'Browser sitemap response exceeds 24000000 bytes (received {body_bytes})', 'apkpure.net')
        # Chromium wraps rendered XML in HTML; retain only the strict XML document.
        pattern = rf'<(?:[\w.-]+:)?{root_name}\b.*?</(?:[\w.-]+:)?{root_name}\s*>'
        for candidate in (body, html.unescape(body)):
            match = re.search(pattern, candidate, re.S)
            if match:
                raw = match.group().encode('utf-8')
                if len(raw) > 8_000_000:
                    raise SyncError('Sitemap exceeds the XML size limit', 'apkpure.net')
                return xml_document(raw, root_name)
        raise SyncError('Browser did not return sitemap XML', 'apkpure.net')

    def close(self):
        if not self.session:
            return
        # Cleanup has its own short timeout, even when the sync budget has expired.
        try:
            request = urllib.request.Request(self.ENDPOINT, compact({'cmd': 'sessions.destroy', 'session': self.session}),
                                             {'Content-Type': 'application/json'})
            with urllib.request.build_opener(NoRedirect()).open(request, timeout=5) as response:
                response.read(100_000)
        except (OSError, ValueError):
            pass
        finally:
            self.session = None

from pathlib import Path
from urllib.parse import urlsplit

def export_sitemaps(out, workers):
    http = Http(19000)
    browser = SitemapBrowser(http)
    root = browser.fetch(INDEX, 'sitemapindex')
    raw = ET.tostring(root, encoding='utf-8', xml_declaration=True)
    maps = sorted({e.findtext(f'{{{NS}}}loc') for e in root.findall(f'{{{NS}}}sitemap') if GAME.fullmatch(e.findtext(f'{{{NS}}}loc', ''))})
    if not maps: raise ValueError('No game sitemaps')
    (out/'sitemaps').mkdir(exist_ok=True)
    (out/'sitemaps/index.xml').write_bytes(raw)
    (out/'manifest.json').write_text(json.dumps(maps))
    packages = set(); failures = []
    def fetch_map(url):
        root = browser.fetch(url, 'urlset')
        raw = ET.tostring(root, encoding='utf-8', xml_declaration=True)
        (out/'sitemaps'/url.rsplit('/',1)[-1]).write_bytes(raw)
        entries=[]
        for e in root.findall(f'{{{NS}}}url'):
            link=e.findtext(f'{{{NS}}}loc',''); package=urlsplit(link).path.rstrip('/').rsplit('/',1)[-1]
            if PACKAGE.fullmatch(package): entries.append({'package':package,'url':link,'lastmod':e.findtext(f'{{{NS}}}lastmod',''),'sitemap':url})
        return entries
    with (out/'sitemap-games.jsonl').open('w') as f, ThreadPoolExecutor(max_workers=1) as pool:
        futures={pool.submit(fetch_map,u):u for u in maps}
        for number,future in enumerate(as_completed(futures),1):
            try:
                for row in future.result():
                    packages.add(row['package']);f.write(json.dumps(row,ensure_ascii=False)+'\n')
            except Exception as e: failures.append({'url':futures[future],'error':str(e)})
            if number%25==0: print(json.dumps({'sitemaps_done':number,'total':len(maps),'packages':len(packages),'errors':len(failures)}),flush=True)
    browser.close()
    (out/'packages.json').write_text(json.dumps(sorted(packages)))
    (out/'sitemap-errors.json').write_text(json.dumps(failures))
    if failures: raise RuntimeError(f'{len(failures)} sitemaps failed; partial files retained')

def download_export_metadata(http, package):
    for attempt in range(3):
        try:
            return download_metadata(http, package)
        except SyncError as error:
            if attempt == 2 or (error.status is not None and error.status not in (408, 425, 429) and error.status < 500):
                raise
            time.sleep(2 ** attempt)

def export_metadata(out, source, slot, slots, workers):
    packages=json.loads(Path(source).read_text())[slot::slots]
    http=Http(19000);completed=0;errors=0
    with (out/f'games-{slot:02}.jsonl').open('w') as f, (out/f'errors-{slot:02}.jsonl').open('w') as err, ThreadPoolExecutor(max_workers=workers) as pool:
        for start in range(0,len(packages),50):
            batch=packages[start:start+50];details={}
            futures={pool.submit(download_export_metadata,http,p):p for p in batch}
            for future in as_completed(futures):
                p=futures[future]
                try: details[p]=future.result()
                except Exception as e:
                    errors+=1;err.write(json.dumps({'package':p,'error':str(e)})+'\n')
            attach_play_metrics(http,details)
            for p,detail in details.items():
                f.write(json.dumps({'package':p,'detail':detail},ensure_ascii=False)+'\n')
            f.flush();err.flush();completed+=len(batch)
            print(json.dumps({'slot':slot,'processed':completed,'total':len(packages),'errors':errors}),flush=True)
    (out/f'summary-{slot:02}.json').write_text(json.dumps({'total':len(packages),'processed':completed,'errors':errors}))
    if errors: raise RuntimeError(f'{errors} failed packages; exported separately for retry')

def main():
    p=argparse.ArgumentParser();p.add_argument('phase',choices=['sitemaps','metadata']);p.add_argument('--output',default='export');p.add_argument('--packages',default='export/packages.json');p.add_argument('--slot',type=int,default=0);p.add_argument('--slots',type=int,default=60);p.add_argument('--workers',type=int,default=50)
    a=p.parse_args();out=Path(a.output);out.mkdir(parents=True,exist_ok=True)
    if a.phase=='sitemaps': export_sitemaps(out,a.workers)
    else: export_metadata(out,a.packages,a.slot,a.slots,a.workers)
if __name__=='__main__': main()
