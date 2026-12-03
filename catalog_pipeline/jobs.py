"""GitHub job entry points for the two provider workflows."""
import argparse
from contextlib import nullcontext
import json
import os
import re
from pathlib import Path
import time
from urllib.parse import urlencode
from urllib.request import urlopen

import ssh_transport
import steam_rankings
from .worker import Worker, PendingWork
from .discovery import PlayDiscovery
from .steam_discovery import SteamDiscovery
from .steam_worker import SteamWorker
from .steam_enrichment import ListingStatus
from .steam_free import store_listing_status
from .steam_fields import parse_store_tags
from .rankings import database_snapshots

WORKERS = 60
PLAN = Path('pipeline-plan.json')
RANKS = Path('pipeline-rankings')


def provenance():
    run = os.environ.get('GITHUB_RUN_ID', '')
    sha = os.environ.get('GITHUB_SHA', '')
    attempt = os.environ.get('GITHUB_RUN_ATTEMPT', '1')
    if not re.fullmatch(r'[1-9][0-9]{0,29}', run) or not re.fullmatch(r'[a-f0-9]{40}', sha) or not re.fullmatch(r'[1-9][0-9]{0,4}', attempt) or int(attempt)>10000:
        raise ValueError('GitHub run provenance required')
    return {'run_id': run, 'sha': sha, 'attempt': int(attempt)}


def rpc(payload, timeout):
    payload = {**payload, 'github': provenance(), 'dispatch_token': os.environ['PIPELINE_DISPATCH_TOKEN']}
    return ssh_transport.request(payload, os.environ['STEAM_SYNC_TOKEN'], timeout, protocol='catalog-database-v2')


def tags():
    url = 'https://api.steampowered.com/IStoreService/GetTagList/v1/?' + urlencode({'input_json': json.dumps({'language': 'english'})})
    with urlopen(url, timeout=30) as response:
        raw = response.read(1_000_001)
    if len(raw) > 1_000_000:
        raise ValueError('Tag dictionary exceeds limit')
    return parse_store_tags(json.loads(raw))


def bind_run(cycle, provider):
    worker = Worker(cycle, rpc)
    worker.request({'schema': 2, 'action': 'bind-run', 'cycle': cycle, 'provider': provider}, time.monotonic()+90)


def prepare(cycle, provider):
    deadline = time.monotonic()+900
    bind_run(cycle, provider)
    discovery = PlayDiscovery(cycle, rpc) if provider == 'google_play' else SteamDiscovery(cycle, rpc)
    plan = {'cycle': cycle, 'provider': provider, 'github': provenance(), 'workers': WORKERS,
            'discovery': discovery.plan(min(deadline,time.monotonic()+300))}
    if provider == 'steam':
        plan['tags'] = tags()
        steam_rankings.plan(RANKS,deadline=deadline)
    PLAN.write_text(json.dumps(plan), encoding='utf8')
    print(json.dumps({'prepared': provider, 'cycle': cycle, 'workers': WORKERS, 'discovery_pages': plan['discovery']['pages']}))


def read_plan(cycle, provider):
    plan = json.loads(PLAN.read_text())
    current = provenance();saved = plan.get('github')
    if plan.get('cycle') != cycle or plan.get('provider') != provider or plan.get('workers') != WORKERS or not isinstance(saved, dict) or saved.get('run_id') != current['run_id'] or saved.get('sha') != current['sha'] or type(saved.get('attempt')) is not int or not 1 <= saved['attempt'] <= current['attempt']:
        raise ValueError('Plan belongs to another run')
    plan['tags'] = {int(k): v for k, v in plan.get('tags', {}).items()}
    return plan


def work(cycle, provider, slot, seconds):
    if not 0 <= slot < WORKERS or not 120 <= seconds <= 21000:
        raise ValueError('Invalid worker bounds')
    plan = read_plan(cycle, provider)
    bind_run(cycle, provider)
    started = time.monotonic()
    deadline = started+seconds
    # Discovery must not starve updates to saved games. Steam's ranking/owner
    # lanes share the first half; unused time is borrowed back after refresh.
    refresh_reserved = max(60, seconds//2)
    collection_deadline = deadline-refresh_reserved
    discovery_deadline = started+(collection_deadline-started)/(2 if provider == 'steam' else 1)
    pending_pages = list(range(slot, plan['discovery']['pages'], WORKERS))
    pending_phases = []
    with (ListingStatus(store_listing_status) if provider == 'steam' else nullcontext(None)) as free_status:
        discovery = PlayDiscovery(cycle, rpc) if provider == 'google_play' else SteamDiscovery(cycle, rpc, plan['tags'], free_status=free_status)
        def discover(until):
            nonlocal pending_pages
            remaining_pages = []
            for index, page in enumerate(pending_pages):
                if time.monotonic() > until-65:
                    remaining_pages.extend(pending_pages[index:])
                    break
                try:
                    print(json.dumps(discovery.run_page(plan['discovery'], page, until)), flush=True)
                except (PendingWork, OSError) as error:
                    # The receipt stays unfinished. Other pages and saved-game
                    # refresh can still make progress during this same run.
                    remaining_pages.append(page)
                    print(json.dumps({'phase':'discovery_pending','page':page,'error':str(error)[:250]}), flush=True)
            pending_pages = remaining_pages
        discover(discovery_deadline)
        # Keep ranking collection before the rate-limited ownership lane.
        if provider == 'steam':
            try:
                steam_rankings.worker(RANKS, slot, deadline=collection_deadline)
            except (PendingWork, OSError, ValueError) as error:
                pending_phases.append('rankings')
                print(json.dumps({'phase':'rankings_pending','error':str(error)[:250]}), flush=True)
        if provider == 'steam' and slot == 0:
            from .steam_owners import SteamOwners
            try:
                SteamOwners(cycle, rpc).run(collection_deadline)
            except (PendingWork, OSError, ValueError) as error:
                pending_phases.append('owners')
                print(json.dumps({'phase':'owners_pending','error':str(error)[:250]}), flush=True)
        remaining = int(deadline-time.monotonic())
        if remaining < 60:
            pending_phases.append('refresh')
        else:
            if provider == 'steam':
                from .steam_enrichment import PublicBuilds
                from collect import fetch_engines
                worker = SteamWorker(cycle, rpc, plan['tags'], builds=PublicBuilds(), engines_fn=fetch_engines, free_status=free_status)
            else:
                worker = Worker(cycle, rpc)
            try:
                print(json.dumps(worker.run(remaining)), flush=True)
            except PendingWork as error:
                pending_phases.append('refresh')
                print(json.dumps({'phase':'refresh_pending','error':str(error)[:250]}), flush=True)
        # A drained refresh often leaves most of its reserve unused. Spend that
        # time on the remaining discovery pages, at most one extra pass.
        if pending_pages and time.monotonic() < deadline-70:
            discover(deadline-5)
        if pending_pages or pending_phases:
            raise PendingWork('Worker checkpointed unfinished work: '+json.dumps({'discovery_pages':len(pending_pages),'phases':pending_phases}))


def finalize(cycle, provider):
    plan = read_plan(cycle, provider)
    bind_run(cycle, provider)
    worker = Worker(cycle, rpc)
    deadline = time.monotonic()+1500
    def call(action, **fields):
        if time.monotonic() > deadline-5:
            raise PendingWork('Finalizer checkpointed before runtime limit')
        return worker.request({'schema': 2, 'cycle': cycle, 'provider': provider, 'action': action, **fields}, min(deadline,time.monotonic()+90))
    if call('discovery-finish')['state'] != 'done':
        raise PendingWork('Discovery pages remain incomplete')
    if provider == 'steam':
        status = call('status')
        if status.get('ready'):
            print(json.dumps({'provider':provider,'cycle':cycle,'ready':True,'status':status}))
            return
        result = steam_rankings.assemble(RANKS)
        # Validate all lists before resolving newly ranked apps in bounded chunks.
        snapshots = database_snapshots(result)
        packages = sorted({entry['package'] for snapshot in snapshots for entry in snapshot['entries']})
        with ListingStatus(store_listing_status) as free_status:
            resolver = SteamDiscovery(cycle, rpc, plan['tags'], free_status=free_status)
            excluded = {}
            for offset in range(0, len(packages), 1000):
                candidates = packages[offset:offset+1000]
                known = call('ranking-known', packages=candidates)['packages']
                if not isinstance(known, list) or len(set(known))!=len(known) or set(known)-set(candidates):
                    raise ValueError('Invalid ranking identity reply')
                known_set=set(known)
                missing=[package for package in candidates if package not in known_set]
                for start in range(0,len(missing),50):
                    chunk=missing[start:start+50]
                    rows, details, omitted, at = resolver.resolve(chunk, [], min(deadline,time.monotonic()+180))
                    receipt = call('ranking-resolve', packages=chunk, records=list(rows.values()),
                                   details=list(details.values()), excluded=omitted, checked_at=at)
                    if receipt.get('state') != 'resolved' or receipt.get('packages') != chunk:
                        raise ValueError('Invalid ranked-game resolution receipt')
                    excluded.update(omitted)
        for snapshot in database_snapshots(result, excluded):
            published = call('ranking-status')['lists']
            if snapshot['list'] not in published:
                call('ranking-publish', snapshot=snapshot)
    status = call('status')
    if not status.get('ready'):
        raise PendingWork('Database receipts show unfinished provider work')
    print(json.dumps({'provider': provider, 'cycle': cycle, 'ready': True, 'status': status}))


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('action', choices=['prepare', 'work', 'finalize'])
    parser.add_argument('--provider', choices=['google_play', 'steam'], required=True)
    parser.add_argument('--cycle', type=int, required=True)
    parser.add_argument('--slot', type=int, default=0)
    parser.add_argument('--seconds', type=int, default=21000)
    args = parser.parse_args()
    if args.action == 'prepare':prepare(args.cycle, args.provider)
    elif args.action == 'work':work(args.cycle, args.provider, args.slot, args.seconds)
    else:finalize(args.cycle, args.provider)


if __name__ == '__main__':main()
