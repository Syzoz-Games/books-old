from .play_transport import open_play
"""Resumable release-only lookups, inside the normal Google Play worker jobs."""
import json
from pathlib import Path
import time
from http.client import HTTPException
from urllib.request import Request, urlopen

from .play import nested, request_body, release_calendar_timestamp
from .worker import Worker, BudgetExhausted, PLAY_URL
from .appstorespy import fetch_releases as fetch_appstorespy_releases
from .appstorespy import retry_delay as appstorespy_retry_delay

REGION_DATA = json.loads((Path(__file__).resolve().parent.parent/'host/play-release-regions.json').read_text())
PREFERRED = ('US', 'GB', 'BR', 'IN', 'ID', 'JP', 'KR', 'DE')
REGIONS = PREFERRED + tuple(r for r in REGION_DATA['regions'] if r not in PREFERRED)
VERSION = REGION_DATA['source_version']


def parse_observations(body, packages):
    """Missing/malformed replies are unknown, never evidence of an absent date."""
    result, seen = {}, set()
    for line in body.splitlines():
        if not line.startswith(b'[['):
            continue
        rows = json.loads(line)
        if not isinstance(rows, list):
            raise ValueError('Invalid release response')
        for row in rows:
            if not isinstance(row, list) or len(row) < 7 or row[:2] != ['wrb.fr', 'Ws7gDc']:
                continue
            package = row[6]
            if not isinstance(package, str) or package not in packages:
                continue
            if package in seen:
                raise ValueError('Duplicate release response identity')
            seen.add(package)
            if row[2] is None and row[5] == [5]:
                result[package] = {'state': 'absent', 'evidence': 'play_rpc_not_found'}
                continue
            try:
                data = json.loads(row[2])
                if nested(data, 1, 3, '12', 0, 0) != package or nested(data, 1, 3, '40') != [[11]]:
                    continue
                values = nested(data, 1, 2)
                if not isinstance(values, list):
                    continue
                if any(v is not None for v in values[:min(10, len(values))] if not isinstance(v, dict)):
                    continue  # A release-only projection cannot contain other positional fields.
                if any(isinstance(v, dict) for v in values[:-1]):
                    continue
                if values and isinstance(values[-1], dict) and set(values[-1]) - {'11'}:
                    continue
                release = nested(values, 10)
                if release is None or isinstance(release, dict):
                    release = nested(values, -1, '11')
                if release is None:
                    result[package] = {'state': 'absent', 'evidence': 'play_release_field_empty'}
                    continue
                stamp, label = nested(release, 1, 0), nested(release, 0)
                if type(stamp) is int and 1 <= stamp <= 253402300799:
                    result[package] = {'state': 'found', 'release_ts': release_calendar_timestamp(stamp, label)}
            except (ValueError, TypeError, OverflowError, OSError):
                continue
    return result


def fetch_region(packages, region, timeout=20):
    if region not in REGIONS:
        raise ValueError('Unknown release region')
    request = Request(PLAY_URL.replace('gl=US', 'gl='+region),
                      data=request_body(packages, fields=(11,)), headers={
                          'Content-Type': 'application/x-www-form-urlencoded', 'User-Agent': 'Mozilla/5.0'})
    with open_play(request,timeout=timeout,opener=urlopen) as response:
        body = response.read(1_000_001)
    if len(body) > 1_000_000:
        raise ValueError('Release projection exceeds limit')
    return parse_observations(body, packages)


class PlayReleaseSearch:
    def __init__(self, cycle, rpc, fetch=fetch_region, clock=time.monotonic, sleep=time.sleep):
        self.worker = Worker(cycle, rpc, clock=clock, sleep=sleep)
        self.fetch = fetch

    def call(self, action, slot, deadline, **fields):
        return self.worker.request({'schema': 2, 'cycle': self.worker.cycle, 'provider': 'google_play',
                                    'action': action, 'slot': slot, 'region_version': VERSION, **fields}, deadline)

    def run(self, slot, deadline):
        while self.worker.clock() < deadline-65:
            # A throttled provider must not consume/defer every saved candidate
            # in a tight loop. Only this optional release lane waits; Play's
            # other lanes continue their catalog work.
            delay = appstorespy_retry_delay()
            if delay > 0:
                self.worker.sleep(min(delay, max(0, deadline-self.worker.clock()-65)))
                continue
            batch = self.call('release-current', slot, deadline)
            games = batch['games']
            if not games:
                return {'state': 'drained', 'phase': 'release_search'}
            if batch.get('appstorespy_only'):
                packages = [g['package'] for g in games]
                request_body(packages)
                lookup = fetch_appstorespy_releases(packages,deadline=time.monotonic()+min(60,max(0,deadline-self.worker.clock()-30)),priority=True)
                results = getattr(lookup, 'outcomes', None)
                if results is None or set(results) != set(packages):
                    raise ValueError('Incomplete preferred-source outcomes')
                receipt = self.worker.request({'schema':2,'cycle':self.worker.cycle,'provider':'google_play',
                    'action':'appstorespy-submit','slot':slot,'results':results}, deadline)
                if receipt.get('state') != 'committed':raise ValueError('Preferred-source retry not committed')
                print(json.dumps({'phase':'appstorespy_retry',**receipt}),flush=True)
                continue
            start = batch['next_region']
            if type(start) is not int or not 0 <= start < len(REGIONS) or not 1 <= len(games) <= 50:
                raise ValueError('Invalid release search batch')
            packages = [g['package'] for g in games]
            request_body(packages)
            results = {g['package']: {'next_region': start, 'listing_revision': g['listing_revision']} for g in games}
            # Existing queued regional work also tries the preferred source
            # before continuing its saved country cursor.
            spy_releases=fetch_appstorespy_releases(packages,deadline=time.monotonic()+min(60,max(0,deadline-self.worker.clock()-45)),priority=True)
            outcomes = getattr(spy_releases, 'outcomes', None)
            if outcomes:
                receipt = self.worker.request({'schema':2,'cycle':self.worker.cycle,'provider':'google_play',
                    'action':'appstorespy-submit','slot':slot,'results':outcomes}, deadline)
                if receipt.get('state') != 'committed':raise ValueError('Preferred-source evidence not committed')
            for package,release in spy_releases.items():
                results[package].update(release_ts=release['release_ts'],release_source='appstorespy')
            active = [p for p in packages if p not in spy_releases]
            # Save at most eight regions at once; interrupted work resumes from
            # the last acknowledged region rather than restarting at the US.
            for index in range(start, min(start+8, len(REGIONS))):
                if not active or self.worker.clock() >= deadline-65:
                    break
                unresolved, observations = list(active), {}
                for attempt in range(3):
                    if not unresolved or self.worker.clock() >= deadline-45:
                        break
                    try:
                        reply = self.fetch(unresolved, REGIONS[index], timeout=min(20, deadline-self.worker.clock()-30))
                    except (OSError, ValueError, TypeError, HTTPException):
                        reply = {}
                    observations.update({p: r for p, r in reply.items() if p in unresolved})
                    unresolved = [p for p in unresolved if p not in observations]
                    if unresolved and attempt < 2:
                        self.worker.sleep(min(2, max(0, deadline-self.worker.clock()-45)))
                continuing = []
                for package in active:
                    observation = observations.get(package)
                    if observation is None:
                        results[package]['unavailable'] = True
                    elif observation.get('state') == 'found':
                        results[package].update(next_region=index+1, release_ts=observation['release_ts'])
                    elif observation.get('state') == 'absent':
                        results[package]['next_region'] = index+1
                        continuing.append(package)
                    else:
                        raise ValueError('Invalid release observation')
                active = continuing
            progressed = {p: r for p, r in results.items() if r['next_region'] > start or r.get('unavailable') or 'release_ts' in r}
            if not progressed:
                raise BudgetExhausted('Release search checkpointed before next region')
            receipt = self.call('release-submit', slot, deadline, start_region=start,
                                checked_at=int(time.time()), results=progressed)
            if receipt.get('state') != 'committed':
                raise ValueError('Release progress not committed')
            print(json.dumps({'phase': 'release_search', 'start_region': start, **receipt}), flush=True)
        raise BudgetExhausted('Release search checkpointed before deadline')
