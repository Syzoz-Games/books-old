"""Bounded database refresh workers. Discovery uses the same provider writers."""
import argparse
from collections import Counter
import json
import os
import random
import time
from http.client import HTTPException
from urllib.request import Request, urlopen
from urllib.error import HTTPError

import ssh_transport
from .play import request_body, parse_response, parse_release_response
from .appstorespy import fetch_releases as fetch_appstorespy_releases
from .checkpoint_transport import CheckpointCapacityBusy, CheckpointLeaseSuperseded

PLAY_URL = 'https://play.google.com/_/PlayStoreUi/data/batchexecute?rpcids=Ws7gDc&hl=en&gl=US&rt=c'
# Release dates can differ by storefront, including when US has a value.
# Release-only enrichment is separate from listing storefront fallback.
PLAY_RELEASE_MARKETS = ('GB', 'BR', 'IN', 'ID', 'JP', 'KR', 'DE')


class PendingWork(RuntimeError):
    """Leave the host-owned lease pending; never report partial work as complete."""


class BudgetExhausted(PendingWork):
    """A clean checkpoint boundary reached its allotted runtime."""

class CheckpointWait(PendingWork):
    """Confirmed capacity wait; work remains pending within its overall budget."""

class CheckpointUnavailable(PendingWork):
    """A replay-safe host request has not been acknowledged after transport retries."""


def fetch_play(packages, timeout=30, discovery=False):
    deadline=time.monotonic()+timeout
    request = Request(PLAY_URL, data=request_body(packages), headers={
        'Content-Type': 'application/x-www-form-urlencoded',
        'User-Agent': 'Mozilla/5.0',
    })
    from .play_transport import open_play
    def listing_open(request, timeout):
        return open_play(request, timeout, opener=urlopen)
    observed = int(time.time())
    try:
        with listing_open(request, timeout=min(90,timeout)) as response:
            body = response.read(8_000_001)
        if len(body) > 8_000_000:
            raise ValueError('Play response exceeds limit')
        records,errors=parse_response(body, packages, observed, discovery=discovery)
    except (OSError,ValueError,HTTPException) as error:
        print(json.dumps({'phase':'play_request_failed','storefront':'US','error_class':type(error).__name__,'http_status':getattr(error,'code',None),'reason':str(error)[:300],'packages':len(packages)}),flush=True)
        # A throttled or failed service is not a country-specific absence.
        if isinstance(error,HTTPError) and (error.code==429 or error.code>=500):raise
        records,errors={},dict.fromkeys(packages,'Provider response unavailable')
    from .play_availability import resolve
    records,errors=resolve(packages,records,errors,deadline,PLAY_URL,listing_open,Request,discovery=discovery)
    if discovery:
        for row in records.values():
            if row.get('availability') == 'removed':row['availability'] = 'excluded'
    # Saved-game refresh never reassigns original release dates. Discovery
    # already excludes known database identities before fetching new games.
    if not discovery:
        for record in records.values():
            for key in ('release_ts','release_date','release_source','release_fallback_ts','appstorespy_check'):
                record.get('play',{}).pop(key,None)
        return records,errors
    candidates=[p for p,row in records.items() if isinstance(row.get('play'),dict)]
    if not candidates:
        return records,errors
    # Verify the game/metrics with Play, then choose its release date separately.
    # AppStoreSpy wins even when Play publishes a different production date.
    spy_releases=fetch_appstorespy_releases(candidates,deadline=deadline-2)
    for package, check in getattr(spy_releases, 'outcomes', {}).items():
        records[package]['play']['appstorespy_check'] = {k:check[k] for k in ('state','reason','checked_at')}
    for package,release in spy_releases.items():
        records[package]['play'].update(release)
        records[package]['play'].pop('release_fallback_ts',None)
    print(json.dumps({'phase':'appstorespy_release','requested':len(candidates),
                      'selected':len(spy_releases),'fallback':len(candidates)-len(spy_releases),
                      'outcomes':dict(Counter(c['state']+':'+c['reason'] for c in getattr(spy_releases,'outcomes',{}).values()))}),flush=True)
    candidates=[p for p in candidates if p not in spy_releases]
    if not candidates:
        return records,errors
    observations=[]
    for market in PLAY_RELEASE_MARKETS:
        remaining=deadline-time.monotonic()
        if remaining<2:
            break
        release_request=Request(PLAY_URL.replace('gl=US','gl='+market),
                                data=request_body(candidates,fields=(11,)),headers={
            'Content-Type':'application/x-www-form-urlencoded','User-Agent':'Mozilla/5.0'})
        try:
            with listing_open(release_request,timeout=min(5,remaining)) as response:
                release_body=response.read(1_000_001)
            if len(release_body)>1_000_000:
                raise ValueError('Release projection exceeds limit')
            releases=parse_release_response(release_body,candidates)
        except (OSError,ValueError,TypeError,UnicodeError,HTTPException):
            # Optional failures preserve all earlier verified dates and metrics.
            observations.append({'market':market,'state':'unavailable'})
            continue
        selected=0
        for package,release in releases.items():
            old=records[package]['play'].get('release_ts')
            if old is None or release['release_ts']<old:
                records[package]['play'].update(release)
                records[package]['play'].pop('release_fallback_ts',None)
                selected+=1
        observations.append({'market':market,'confirmed':len(releases),'earlier_selected':selected})
    if observations:
        print(json.dumps({'phase':'release_dates','requested':len(candidates),
                          'markets':observations,'selection':'earliest_confirmed_checked_storefront',
                          'missing_values':'preserved'}),flush=True)
    return records,errors



class Worker:
    def __init__(self, cycle, rpc, fetch=fetch_play, clock=time.monotonic, sleep=time.sleep):
        if type(cycle) is not int or cycle < 1:
            raise ValueError('Invalid cycle')
        self.cycle, self.rpc, self.fetch = cycle, rpc, fetch
        self.clock, self.sleep = clock, sleep
        self.pending_claim = None
        self.pending_payload = None

    provider = 'google_play'
    wait_for_leases = False

    def validate_packages(self, packages):
        request_body(packages)

    def begin_batch(self):
        pass

    def submission_fields(self, records):
        return {'records': records}

    def enrich_records(self, records, deadline):
        from .market_ratings import enrich_market_ratings
        return enrich_market_ratings(records, getattr(self, "market_codes", {}), deadline, clock=self.clock)

    def request(self, payload, deadline):
        """Keep this exact object through all retries after an ambiguous response."""
        attempt = 0
        last_error = None
        capacity_only = True
        while self.clock() < deadline - 1:
            try:
                return self.rpc(payload, min(45, deadline - self.clock()))
            except OSError as error:
                capacity_only = capacity_only and isinstance(error, CheckpointCapacityBusy)
                last_error = type(error).__name__+': '+str(error)[:160]
                attempt += 1
                delay = min(2 ** min(attempt, 4), max(0, deadline - self.clock()))
                if getattr(error, 'retry_jitter', False):
                    delay = min(random.uniform(2, 4), max(0, deadline - self.clock()))
                self.sleep(delay)
        pending = CheckpointWait if last_error is not None and capacity_only else CheckpointUnavailable
        raise pending('Host checkpoint remains unacknowledged for '+str(payload.get('action'))+(' ('+last_error+')' if last_error else ''))

    def submit_pending(self, deadline):
        """Keep the exact payload across scheduling slices and ambiguous replies."""
        payload = self.pending_payload
        try:
            receipt = self.request(payload, min(deadline, self.clock()+90))
        except CheckpointLeaseSuperseded:
            self.pending_payload = None
            self.pending_claim = None
            print(json.dumps({'phase':'refresh_superseded','batch':payload['batch']}),flush=True)
            return {'state':'superseded'}
        if receipt.get('state') not in ('committed', 'queued', 'staged') or receipt.get('cycle') != self.cycle or receipt.get('batch') != payload['batch']:
            raise RuntimeError('Invalid commit receipt')
        if receipt['state'] == 'queued' and (self.provider != 'google_play' or type(receipt.get('queue_id')) is not int or receipt['queue_id'] < 1):
            raise RuntimeError('Invalid durable acceptance receipt')
        self.pending_payload = None
        self.pending_claim = None
        print(json.dumps({'phase':'refresh_receipt','batch':payload['batch'],
                          'state':receipt['state']}),flush=True)
        return receipt

    def run(self, seconds=900):
        if not 60 <= seconds <= 21000:
            raise ValueError('Worker runtime must be 60–21000 seconds')
        deadline = self.clock() + seconds
        submitted = 0
        queued = 0
        deferred_total = 0
        while self.clock() < deadline - 65:
            if self.pending_payload is not None:
                receipt = self.submit_pending(deadline)
                if receipt['state'] == 'superseded':continue
                if receipt['state'] in ('queued', 'staged'):queued += 1
                else:
                    submitted += 1
                    deferred_total += receipt.get('result', {}).get('deferred_observations', 0)
                continue
            claim = self.pending_claim
            if claim is None:
                claim = self.request({'schema': 2, 'action': 'claim', 'cycle': self.cycle,
                                      'provider': self.provider, 'limit': 50}, min(deadline, self.clock() + 90))
            state = claim.get('state')
            if state == 'drained':
                if self.wait_for_leases:
                    status = self.request({'schema': 2, 'action': 'status', 'cycle': self.cycle,
                                           'provider': self.provider}, min(deadline, self.clock()+90))
                    leased = status.get('batches', {}).get('leased')
                    if type(leased) is not int or leased < 0:
                        raise RuntimeError('Invalid outstanding lease count')
                    if leased:
                        # Another worker may finish, or an abandoned lease may
                        # expire. Keep claiming within this slice so a retry
                        # cannot exit just before unfinished work becomes due.
                        delay = min(30, max(0, deadline-self.clock()-65))
                        if delay > 0:self.sleep(delay)
                        continue
                # This means no allocation is available, not that the provider is complete.
                return {'state': 'drained', 'batches_submitted': submitted, 'batches_queued': queued, 'deferred_observations': deferred_total}
            if state == 'paused':
                raise PendingWork('Pipeline is paused')
            if state != 'claimed' or claim.get('cycle') != self.cycle or claim.get('provider') != self.provider:
                raise RuntimeError('Invalid claim response')
            packages = [g['package'] for g in claim['games']]
            if not packages or len(packages)>50 or any(not isinstance(p,str) for p in packages) or len(set(packages))!=len(packages):
                raise RuntimeError('Invalid claim identities')
            self.pending_claim = claim
            invalid = {}
            for package in packages:
                try:
                    self.validate_packages([package])
                except ValueError:
                    invalid[package] = {'code':'invalid_saved_identity','checked_at':int(time.time())}
            packages = [p for p in packages if p not in invalid]
            self.market_codes = {g["package"]: g.get("market_codes", []) for g in claim["games"]}
            self.begin_batch()
            if self.provider == 'google_play':
                from .play_availability import seed_checks
                seed_checks(claim['games'])
            records, remaining = {}, packages
            failures = {}
            # Retry only unresolved provider reads. Never send an incomplete batch.
            for attempt in range(3):
                if not remaining:
                    break
                if self.clock() > deadline - 35:
                    raise PendingWork('Runtime ended with a pending provider batch')
                try:
                    found, errors = self.fetch(remaining, timeout=min(300 if self.provider == 'google_play' else 30, deadline - self.clock() - 5))
                except (OSError, ValueError, HTTPException) as error:
                    print(json.dumps({'phase':'provider_retry','lane':'refresh','attempt':attempt+1,
                                      'error_class':type(error).__name__,'http_status':getattr(error,'code',None),
                                      'packages':len(remaining)}),flush=True)
                    found, errors = {}, {p: 'Provider response unavailable' for p in remaining}
                if set(found) - set(remaining) or set(errors) - set(remaining) or set(found) & set(errors):
                    raise RuntimeError('Invalid provider response coverage')
                failures.update(errors)
                records.update(found)
                remaining = [p for p in packages if p not in records]
                if not remaining:
                    break
                if attempt < 2:
                    self.sleep(2 ** (attempt + 1))
            deferred = dict(invalid)
            for package in remaining:
                reason = failures.get(package)
                if isinstance(reason, dict) and reason.get('code') in ('play_country_unconfirmed','play_non_game_category','play_category_unavailable','steam_listing_unavailable','steam_ineligible_listing','steam_title_unavailable','steam_platform_unavailable','steam_identity_alias'):
                    detail = {k:v for k,v in reason.items() if k in ('code','category','source_result','type','windows','title','canonical_appid','store_url_path','country_availability')}
                else:
                    detail = {'code':'provider_read_failed'}
                deferred[package] = {**detail, 'checked_at':int(time.time())}
            if not records and any(r['code']=='provider_read_failed' for r in deferred.values()):
                raise PendingWork('Whole provider batch unavailable; keep its lease for retry')
            records = self.enrich_records(records, deadline)
            payload = {'schema': 2, 'action': 'submit', 'cycle': self.cycle,
                       'provider': self.provider, 'batch': claim['batch'],
                       'lease_token': claim['lease_token'], 'async_accept': self.provider == 'google_play', **self.submission_fields(records), 'deferred':deferred}
            self.pending_payload = payload
            receipt = self.submit_pending(deadline)
            if receipt['state'] == 'superseded':continue
            if receipt['state'] in ('queued', 'staged'):
                queued += 1
                # Host owns this batch now. Its result remains pending until the drainer commits.
                continue
            submitted += 1
            # The host can isolate invalid records after provider parsing succeeds.
            deferred_count = receipt.get('result', {}).get('deferred_observations', len(deferred))
            deferred_total += deferred_count
            if deferred_count:
                print(f'::warning::{deferred_count} {self.provider} observations deferred; saved values retained and issues recorded.', flush=True)
        raise BudgetExhausted('Runtime ended before the host scan drained')


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--provider', choices=['google_play', 'steam'], default='google_play')
    parser.add_argument('--cycle', required=True, type=int)
    parser.add_argument('--seconds', type=int, default=21000)
    args = parser.parse_args()
    token = os.environ['STEAM_SYNC_TOKEN']
    def rpc(payload, timeout):
        return ssh_transport.request(payload, token, timeout, protocol='catalog-database-v2')
    if args.provider == 'steam':
        from .steam_worker import SteamWorker
        worker = SteamWorker(args.cycle, rpc)
    else:
        worker = Worker(args.cycle, rpc)
    result = worker.run(args.seconds)
    print(json.dumps(result))


if __name__ == '__main__':
    main()
