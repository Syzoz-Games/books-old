"""Coalesce independent, replay-safe discovery checkpoints into bounded HTTP calls."""
from collections import deque
import json
import random
import threading
import time

from .checkpoint_transport import CheckpointCapacityBusy

ACTIONS = frozenset(('discovery-pages-current',
                     'discovery-known', 'discovery-page', 'discovery-submit'))
MAX_ITEMS = 100
MAX_BYTES = 4_000_000
MAX_SAVES = 10

class BatchCapacityBusy(CheckpointCapacityBusy):
    # Keep callers released from the same packet together on their next attempt.
    # The packet's own retry already used jitter against other GitHub workers.
    retry_jitter = False


class BatchedRPC:
    """One calling thread dispatches each batch; no detached writer threads.

    Claims and refresh submissions retain their existing transport and leases.
    Every discovery item retains its own deadline, receipt and retry identity.
    """
    def __init__(self, rpc, gather_seconds=.2, retry_delay=None):
        self.rpc = rpc
        self.gather_seconds = gather_seconds
        self.retry_delay = retry_delay or (lambda: random.uniform(2, 4))
        self.condition = threading.Condition()
        self.pending = deque()
        self.dispatching = False
        self.calls = self.items = self.peak = 0
        self.capacity_retries = 0

    def snapshot(self):
        with self.condition:
            return {'checkpoint_batches': self.calls,
                    'batched_checkpoint_requests': self.items,
                    'max_checkpoint_batch': self.peak,
                    'checkpoint_batch_capacity_retries': self.capacity_retries}

    def __call__(self, payload, timeout):
        if (not isinstance(payload, dict) or payload.get('schema') != 2 or
                type(payload.get('cycle')) is not int or payload['cycle'] < 1 or
                payload.get('provider') != 'google_play' or payload.get('action') not in ACTIONS):
            return self.rpc(payload, timeout)
        size = len(json.dumps(payload, ensure_ascii=False, allow_nan=False,
                              separators=(',', ':')).encode()) + 1
        if size > MAX_BYTES:
            return self.rpc(payload, timeout)
        ticket = {'key': object(), 'payload': payload, 'size': size, 'deadline': time.monotonic()+timeout,
                  'active': False, 'done': False}
        with self.condition:
            self.pending.append(ticket)
            self.condition.notify_all()
        while True:
            with self.condition:
                if ticket['done']:
                    if 'error' in ticket:
                        raise ticket['error']
                    return ticket['reply']
                remaining = ticket['deadline'] - time.monotonic()
                if remaining <= 0 and not ticket['active']:
                    self.pending.remove(ticket)
                    raise CheckpointCapacityBusy('Discovery checkpoint waited for batch admission')
                if self.dispatching or not self.pending:
                    self.condition.wait(max(.01, remaining))
                    continue
                self.dispatching = True
                until = min(time.monotonic()+self.gather_seconds,
                            self.pending[0]['deadline']-.01)
                while len(self.pending) < MAX_ITEMS and time.monotonic() < until:
                    self.condition.wait(until-time.monotonic())
                batch, size_sum, saves = [], 0, 0
                cycle = self.pending[0]['payload']['cycle'] if self.pending else None
                while self.pending and len(batch) < MAX_ITEMS:
                    item = self.pending[0]
                    if item['deadline'] <= time.monotonic():
                        self.pending.popleft()
                        item.update(done=True, error=CheckpointCapacityBusy('Discovery batch admission expired'))
                        continue
                    is_save = item['payload']['action'] == 'discovery-submit'
                    if (item['payload']['cycle'] != cycle or size_sum+item['size'] > MAX_BYTES or
                            saves+is_save > MAX_SAVES):
                        break
                    self.pending.popleft()
                    item['active'] = True
                    batch.append(item)
                    size_sum += item['size']
                    saves += is_save
            # Network work runs without the condition lock, so new lanes can queue.
            try:
                if batch:
                    self._dispatch(batch)
            finally:
                with self.condition:
                    self.dispatching = False
                    self.condition.notify_all()

    def _dispatch(self, batch):
        try:
            timeout = min(item['deadline'] for item in batch)-time.monotonic()
            if timeout <= 0:
                raise CheckpointCapacityBusy('Discovery batch budget exhausted before dispatch')
            with self.condition:
                self.calls += 1
                self.items += len(batch)
                self.peak = max(self.peak, len(batch))
            if len(batch) == 1:
                rows = [{'index': 0, 'status': 'ok',
                         'reply': self.rpc(batch[0]['payload'], timeout)}]
            else:
                first = batch[0]['payload']
                result = self._send_batch({'schema': 2, 'cycle': first['cycle'], 'provider': 'google_play',
                                           'action': 'checkpoint-batch',
                                           'requests': [item['payload'] for item in batch]},
                                          min(item['deadline'] for item in batch))
                rows = result.get('results')
                if result.get('schema') != 2 or not isinstance(rows, list) or len(rows) != len(batch):
                    raise RuntimeError('Invalid discovery batch response coverage')
            seen = set()
            for row in rows:
                if (not isinstance(row, dict) or type(row.get('index')) is not int or
                        not 0 <= row['index'] < len(batch) or row['index'] in seen or
                        row.get('status') not in ('ok', 'busy', 'rejected', 'unavailable') or
                        row['status'] == 'ok' and (not isinstance(row.get('reply'), dict) or 'error' in row['reply'])):
                    raise RuntimeError('Invalid discovery batch receipt')
                seen.add(row['index'])
            with self.condition:
                for row in rows:
                    item = batch[row['index']]
                    if row['status'] == 'ok':
                        item['reply'] = row['reply']
                    else:
                        error = {'busy': CheckpointCapacityBusy, 'rejected': RuntimeError,
                                 'unavailable': OSError}[row['status']]
                        item['error'] = error('Batched '+item['payload']['action']+' checkpoint '+row['status'])
                    item['done'] = True
        except Exception as error:
            with self.condition:
                for item in batch:
                    item.update(done=True, error=error)

    def _send_batch(self, payload, deadline):
        # A confirmed admission refusal executed no batch members. Retry this
        # exact packet together, rather than scattering its lanes across 100
        # different jitter delays. Yield after eight seconds so later packets
        # retain their opportunity within the original per-request deadlines.
        until = min(deadline, time.monotonic()+8)
        last = None
        while True:
            remaining = deadline-time.monotonic()
            if remaining <= 0 or last is not None and time.monotonic() >= until:
                raise BatchCapacityBusy(str(last or 'Discovery batch admission deadline reached')) from None
            try:
                return self.rpc(payload, remaining)
            except CheckpointCapacityBusy as error:
                last = error
                with self.condition:
                    self.capacity_retries += 1
                time.sleep(min(self.retry_delay(), max(0, until-time.monotonic())))
