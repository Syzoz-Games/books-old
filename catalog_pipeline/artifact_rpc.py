"""Worker-local collection journal. Staged receipts are NOT database commits.

The server exports immutable assignments before dispatch. Runners only read
providers and write this journal; the host imports uploaded journals separately.
"""
import hashlib
import json
from pathlib import Path
import sqlite3
import threading


def wire(value):
    return json.dumps(value, ensure_ascii=False, separators=(',', ':'),
                      sort_keys=True, allow_nan=False)


class ArtifactRPC:
    def __init__(self, path, assignment, known=()):
        self.assignment = assignment
        self.cycle, self.provider, self.slot = (assignment[k] for k in ('cycle', 'provider', 'slot'))
        if self.provider not in ('google_play', 'steam') or not 0 <= self.slot < 60:
            raise ValueError('Invalid artifact assignment')
        self.known = frozenset(known)
        self.lock = threading.RLock()
        self.db = sqlite3.connect(path, check_same_thread=False)
        self.db.execute('PRAGMA journal_mode=WAL')
        self.db.execute('PRAGMA synchronous=FULL')
        self.db.executescript('''
          CREATE TABLE IF NOT EXISTS identity(value TEXT NOT NULL);
          CREATE TABLE IF NOT EXISTS claims(id INTEGER PRIMARY KEY, value TEXT NOT NULL, state TEXT NOT NULL);
          CREATE TABLE IF NOT EXISTS pages(id INTEGER PRIMARY KEY, value TEXT NOT NULL);
          CREATE TABLE IF NOT EXISTS retries(package TEXT PRIMARY KEY);
          CREATE TABLE IF NOT EXISTS journal(seq INTEGER PRIMARY KEY, hash TEXT UNIQUE NOT NULL,
            request TEXT NOT NULL, receipt TEXT NOT NULL);
        ''')
        identity = hashlib.sha256(wire(assignment).encode()).hexdigest()
        saved = self.db.execute('SELECT value FROM identity').fetchone()
        if saved and saved[0] != identity:
            self.db.close()
            raise ValueError('Journal belongs to another assignment')
        with self.db:
            if not saved:
                self.db.execute('INSERT INTO identity VALUES(?)', (identity,))
                for claim in assignment.get('claims', []):
                    if claim.get('cycle') != self.cycle or claim.get('provider') != self.provider:
                        raise ValueError('Mismatched claim assignment')
                    self.db.execute('INSERT INTO claims VALUES(?,?,?)', (claim['batch'], wire(claim), 'ready'))
                self.db.executemany('INSERT INTO retries VALUES(?)',
                                    ((p,) for p in assignment.get('retries', [])))
            # Interrupted provider fetches can be fetched again. Staged results
            # are immutable and never refetched during local resumption.
            self.db.execute("UPDATE claims SET state='ready' WHERE state='taken'")

    def __call__(self, payload, timeout=45):
        if (payload.get('schema') != 2 or payload.get('cycle') != self.cycle
                or payload.get('provider') != self.provider):
            raise ValueError('Request is outside artifact assignment')
        encoded = wire(payload)
        digest = hashlib.sha256(encoded.encode()).hexdigest()
        with self.lock, self.db:
            old = self.db.execute('SELECT receipt FROM journal WHERE hash=?', (digest,)).fetchone()
            if old and payload['action'] != 'discovery-page':
                return json.loads(old[0])
            # Registration also reads the CURRENT page cursor. Replaying its
            # initial receipt after a later chunk fails would rewind to zero,
            # refetch committed observations and reject their changed payload.
            # _call validates the immutable page identity and returns current
            # state without journaling the registration a second time.
            reply, mutation = self._call(payload)
            if mutation:
                self.db.execute('INSERT INTO journal(hash,request,receipt) VALUES(?,?,?)',
                                (digest, encoded, wire(reply)))
            return reply

    def _page(self, number):
        if type(number) is not int or number < 0 or number % 60 != self.slot:
            raise ValueError('Discovery page belongs to another worker')
        row = self.db.execute('SELECT value FROM pages WHERE id=?', (number,)).fetchone()
        return json.loads(row[0]) if row else None

    def _call(self, p):
        action = p['action']
        if action == 'bind-run':
            return {'state': 'local_collection'}, False
        if action == 'claim':
            row = self.db.execute("SELECT id,value FROM claims WHERE state='ready' ORDER BY id LIMIT 1").fetchone()
            if not row:
                return {'state': 'drained'}, False
            self.db.execute("UPDATE claims SET state='taken' WHERE id=?", (row[0],))
            return json.loads(row[1]), False
        if action == 'status':
            # Steam's legacy worker asks whether OTHER runners have live leases.
            # Offline collectors do not wait for them; the host completion gate
            # checks every exported assignment and imported artifact separately.
            return {'ready': False, 'delivery': 'local', 'batches': {'leased': 0}}, False
        if action == 'submit':
            row = self.db.execute('SELECT value,state FROM claims WHERE id=?', (p['batch'],)).fetchone()
            if not row or json.loads(row[0])['lease_token'] != p['lease_token']:
                raise ValueError('Unassigned result batch')
            if row[1] == 'staged':
                raise ValueError('Conflicting staged batch')
            self.db.execute("UPDATE claims SET state='staged' WHERE id=?", (p['batch'],))
            return {'state': 'staged', 'cycle': self.cycle, 'batch': p['batch']}, True
        if action == 'discovery-known':
            return {'packages': [v for v in p['packages'] if v in self.known]}, False
        if action == 'discovery-pages-current':
            result = []
            for number in p['pages']:
                state = self._page(number)
                if state is not None:
                    result.append({'page': number, 'processed': state['processed'], 'total': state['total']})
            return {'pages': result}, False
        if action == 'discovery-page-current':
            return {'page': self._page(p['page'])}, False
        if action == 'discovery-page':
            old = self._page(p['page'])
            if old:
                if old['content_hash'] != p['content_hash'] or old['total'] != p['total']:
                    raise ValueError('Discovery snapshot changed')
                return old, False
            state = {'processed': 0, 'total': p['total'], 'content_hash': p['content_hash']}
            if 'packages' in p:
                state['packages'] = p['packages']
            self.db.execute('INSERT INTO pages VALUES(?,?)', (p['page'], wire(state)))
            return state, True
        if action == 'discovery-submit':
            state = self._page(p['page'])
            if not state or state['processed'] != p['offset']:
                raise ValueError('Noncontiguous discovery result')
            state['processed'] += len(p['packages'])
            if state['processed'] > state['total']:
                raise ValueError('Discovery exceeds assigned page')
            self.db.execute('UPDATE pages SET value=? WHERE id=?', (wire(state), p['page']))
            return {'processed': state['processed']}, True
        if action == 'discovery-retry-current':
            if p['slot'] != self.slot:
                raise ValueError('Unassigned retry slot')
            return {'packages': [r[0] for r in self.db.execute('SELECT package FROM retries ORDER BY package LIMIT 50')]}, False
        if action == 'discovery-retry-submit':
            if p['slot'] != self.slot or not p['packages']:
                raise ValueError('Unassigned retry result')
            for package in p['packages']:
                if self.db.execute('DELETE FROM retries WHERE package=?', (package,)).rowcount != 1:
                    raise ValueError('Retry package was not assigned')
            return {'state': 'staged', 'processed': len(p['packages']), 'delivery': 'local'}, True
        raise ValueError('Unsupported offline action: '+str(action))

    def export(self, destination, discovery_pages):
        """Publish only fully collected assignments; the host still must apply."""
        with self.lock:
            pending = self.db.execute("SELECT COUNT(*) FROM claims WHERE state!='staged'").fetchone()[0]
            retries = self.db.execute('SELECT COUNT(*) FROM retries').fetchone()[0]
            expected = len(range(self.slot, discovery_pages, 60))
            pages = [json.loads(r[0]) for r in self.db.execute('SELECT value FROM pages')]
            if pending or retries or len(pages) != expected or any(p['processed'] != p['total'] for p in pages):
                raise ValueError('Cannot export complete result with unfinished assignments')
            path = Path(destination)
            with path.open('w', encoding='utf8') as output:
                for seq, request in self.db.execute('SELECT seq,request FROM journal ORDER BY seq'):
                    output.write(wire({'seq': seq, 'request': json.loads(request)})+'\n')
            with path.open('rb') as source:
                digest = hashlib.file_digest(source, 'sha256').hexdigest()
            return {'cycle': self.cycle, 'provider': self.provider, 'slot': self.slot,
                    'state': 'collected', 'commands': self.db.execute('SELECT COUNT(*) FROM journal').fetchone()[0],
                    'sha256': digest}

    def close(self):
        self.db.close()
