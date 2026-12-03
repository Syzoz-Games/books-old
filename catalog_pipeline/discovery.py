"""Play sitemap discovery sharing the canonical listing parser and database writer."""
import hashlib
import time
from play_discovery import BASE, manifest, sitemap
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
        url = f"{BASE}play_sitemaps_{plan['snapshot']}-{number}-of-{plan['pages']}.xml.gz"
        packages, _ = sitemap(url)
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
                found, errors = fetch_play(needed, discovery=True)
                for p, row in found.items():
                    if row.get('availability') in ('removed', 'excluded'):
                        excluded[p] = row
                    else:
                        records[p] = row
                needed = [p for p in needed if p not in found]
                if needed and attempt < 2:
                    self.worker.sleep(2**(attempt+1))
            if needed:
                raise PendingWork(f'{len(needed)} discovery identities unresolved')
            receipt = self.call('discovery-submit', deadline, page=number, offset=offset,
                                packages=chunk, records=records, excluded=excluded)
            if receipt.get('processed') != offset+len(chunk):
                raise ValueError('Invalid discovery receipt')
            offset = receipt['processed']
        return {'page': number, 'processed': offset}
