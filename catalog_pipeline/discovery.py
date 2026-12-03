"""Play sitemap discovery sharing the canonical listing parser and database writer."""
from http.client import HTTPException
import hashlib
import json
import time
from play_discovery import manifest, sitemap, sitemap_url
from .worker import Worker, fetch_play, PendingWork


class PlayDiscovery:
    def __init__(self, cycle, rpc, clock=time.monotonic, sleep=time.sleep):
        self.cycle = cycle
        self.worker = Worker(cycle, rpc, clock=clock, sleep=sleep)

    def call(self, action, deadline, **fields):
        return self.worker.request({'schema': 2, 'cycle': self.cycle, 'provider': 'google_play',
                                    'action': action, **fields}, min(deadline, self.worker.clock()+90))

    def plan(self, deadline):
        saved = self.call('discovery-current', deadline).get('manifest')
        if saved is not None:
            return saved
        tag, pages = manifest()
        return self.call('discovery-plan', deadline, manifest={'snapshot': tag, 'pages': pages})

    def run_page(self, plan, number, deadline):
        saved = self.call('discovery-page-current', deadline, page=number).get('page')
        if saved is not None:
            if not isinstance(saved, dict) or type(saved.get('processed')) is not int or type(saved.get('total')) is not int or not 0 <= saved['processed'] <= saved['total'] <= 100000:
                raise ValueError('Invalid saved discovery page')
            if saved['processed'] == saved['total']:
                return {'page': number, 'processed': saved['processed']}
        if self.worker.clock() > deadline-65:
            raise PendingWork('Discovery page remains unfinished')
        url = sitemap_url(plan['snapshot'], number, plan['pages'])
        packages, _ = sitemap(url, deadline=deadline-35)
        if packages is None:
            raise ValueError('Expected full discovery page')
        digest = hashlib.sha256('\n'.join(packages).encode()).hexdigest()
        state = self.call('discovery-page', deadline, page=number, content_hash=digest, total=len(packages))
        offset = state['processed']
        if type(offset) is not int or not 0 <= offset <= len(packages):
            raise ValueError('Invalid discovery cursor')
        while offset < len(packages):
            if self.worker.clock() > deadline-65:
                raise PendingWork('Discovery page remains unfinished')
            chunk = packages[offset:offset+50]
            known = self.call('discovery-known', deadline, packages=chunk)['packages']
            if not isinstance(known, list) or set(known)-set(chunk):
                raise ValueError('Invalid known identity reply')
            needed = [p for p in chunk if p not in known]
            records, excluded = {}, {}
            for attempt in range(3):
                if not needed:
                    break
                if self.worker.clock() >= deadline-35:
                    raise PendingWork('Discovery listing reads reached deadline')
                try:
                    found, errors = fetch_play(needed, timeout=min(30, deadline-self.worker.clock()-15), discovery=True)
                except (OSError, ValueError, HTTPException):
                    found, errors = {}, {p: 'Provider response unavailable' for p in needed}
                if set(found)-set(needed) or set(errors)-set(needed) or set(found)&set(errors):
                    raise ValueError('Invalid discovery response coverage')
                for p, row in found.items():
                    if row.get('availability') in ('removed', 'excluded'):
                        excluded[p] = row
                    else:
                        records[p] = row
                needed = [p for p in needed if p not in found]
                if needed and attempt < 2:
                    delay=2**(attempt+1)
                    if self.worker.clock()+delay >= deadline-35:
                        raise PendingWork('Discovery retry reached deadline')
                    self.worker.sleep(delay)
            if needed:
                summary = {p: errors.get(p, 'Missing provider observation') for p in needed[:8]}
                raise PendingWork(f'Page {number}: {len(needed)} discovery identities unresolved: '+json.dumps(summary, ensure_ascii=True))
            receipt = self.call('discovery-submit', deadline, page=number, offset=offset,
                                packages=chunk, records=records, excluded=excluded)
            if receipt.get('processed') != offset+len(chunk):
                raise ValueError('Invalid discovery receipt')
            offset = receipt['processed']
        return {'page': number, 'processed': offset}
