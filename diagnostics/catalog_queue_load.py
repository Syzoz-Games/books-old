"""Bounded authenticated HTTPS test of an isolated database; never live records."""
import concurrent.futures as cf
import json
import os
import random
import time
from pathlib import Path
from urllib.error import HTTPError
from urllib.request import Request, HTTPRedirectHandler, build_opener, urlopen


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def main():
    token = os.environ['STEAM_SYNC_TOKEN']
    nonce = os.environ['PROBE_NONCE']
    endpoint = 'https://syzoz.com/chart/catalog-queue-capacity-test.php'

    def call(action, **fields):
        wire = json.dumps({'token': token, 'nonce': nonce, 'action': action, **fields}).encode()
        start = time.monotonic()
        retries = 0
        while time.monotonic() - start < 90:
            try:
                req = Request(endpoint, data=wire, headers={'Content-Type': 'application/json'})
                with build_opener(NoRedirect()).open(req, timeout=20) as response:
                    return json.loads(response.read(6004097)), retries
            except HTTPError as exc:
                code = exc.code
                exc.close()
                if code not in (429, 503):
                    raise RuntimeError('Test HTTP status ' + str(code)) from None
            except OSError:
                pass
            retries += 1
            time.sleep(random.uniform(0.5, 2))
        raise RuntimeError('Test request retry budget exhausted')

    def website():
        start = time.monotonic()
        with urlopen('https://syzoz.com/chart/', timeout=15) as response:
            response.read(256)
            return {'status': response.status, 'seconds': round(time.monotonic() - start, 3)}

    fixtures, _ = call('fixtures')
    requests = fixtures['requests']
    if not 40 <= len(requests) <= 100:
        raise ValueError('Bounded test fixture required')
    before = website()
    start = time.monotonic()
    with cf.ThreadPoolExecutor(max_workers=len(requests)) as pool:
        replies = list(pool.map(lambda r: call('accept', request=r), requests))
    intake = time.monotonic() - start
    if any(r['state'] not in ('queued', 'committed') for r, _ in replies):
        raise RuntimeError('Missing durable receipt')
    report = {'parallel_clients': len(requests), 'games_submitted': len(requests) * 50,
              'intake_seconds': intake, 'intake_retries': sum(n for _, n in replies),
              'website_before': before}
    print(json.dumps(report), flush=True)
    deadline = start + 300
    while True:
        status, _ = call('status')
        if status['ready']:
            break
        if time.monotonic() > deadline:
            raise RuntimeError('Queue failed to drain within test budget')
        time.sleep(3)
    if status['saved_games_verified'] != len(requests) * 50 or int(status['states'].get('done', 0)) != len(requests):
        raise RuntimeError('Saved records do not match accepted records')
    report.update(end_to_end_seconds=time.monotonic() - start, status=status, website_after=website())
    # Reordered object keys simulate reserialization after a lost acknowledgement.
    with cf.ThreadPoolExecutor(max_workers=len(requests)) as pool:
        replays = list(pool.map(lambda r: call('accept', request=dict(reversed(list(r.items())))), requests))
    if any(r['state'] != 'committed' for r, _ in replays):
        raise RuntimeError('Replay did not return committed receipt')
    report['committed_replays_verified'] = len(replays)
    Path('host-load-results.json').write_text(json.dumps(report, indent=2))
    print(json.dumps(report), flush=True)


if __name__ == '__main__':
    main()
