"""Independent Play lanes; bounded provider reads and one host request per job."""
from collections import deque
from concurrent.futures import ThreadPoolExecutor, as_completed
import json
import os
import threading
import time

from .worker import fetch_play, PendingWork
from .checkpoint_transport import CheckpointCapacityBusy


class SerializedRPC:
    """One host request at a time, with bounded turns for release checkpoints.

    Fifty bulk lanes must not exhaust the single release lane's entire request
    budget before it reaches the host. Alternate a waiting release request with
    ordinary FIFO work; never add a second connection or delay an active call.
    """
    def __init__(self, rpc):
        self.rpc = rpc
        self.condition = threading.Condition()
        self.waiters = deque()
        self.drained = {}

    def __call__(self, payload, timeout):
        deadline = time.monotonic()+timeout
        priority = 0
        if isinstance(payload, dict) and payload.get('provider') == 'google_play':
            if payload.get('action') in ('release-current', 'release-submit', 'appstorespy-submit'):priority = 2
            elif payload.get('action') == 'submit':priority = 1
        ticket = (object(), priority)
        with self.condition:
            self.waiters.append(ticket)
            while self.waiters[0] is not ticket:
                left = deadline-time.monotonic()
                if left <= 0:
                    self.waiters.remove(ticket)
                    self.condition.notify_all()
                    raise CheckpointCapacityBusy('Host request waited for the local checkpoint queue')
                self.condition.wait(left)
        try:
            # Concurrent lanes often discover that this cycle's saved-game scan
            # has ended together. Reuse that read briefly; never cache a lease.
            key = (payload.get('cycle'),payload.get('provider')) if isinstance(payload,dict) and payload.get('action')=='claim' else None
            if key is not None and self.drained.get(key,0)>time.monotonic():
                return {'state':'drained'}
            left = deadline-time.monotonic()
            if left <= 0:
                raise CheckpointCapacityBusy('Host request budget exhausted in local checkpoint queue')
            result = self.rpc(payload, left)
            if key is not None and result.get('state')=='drained':
                self.drained[key]=time.monotonic()+3
            return result
        finally:
            with self.condition:
                assert self.waiters.popleft() is ticket
                # Round-robin release, durable saves and bulk requests. A save
                # must not sit behind all 49 other lanes' allocation requests.
                # FIFO within each class; no class can starve another.
                for next_priority in ((priority-1)%3, (priority-2)%3, priority):
                    waiting = next((w for w in self.waiters if w[1] == next_priority), None)
                    if waiting is not None:
                        self.waiters.remove(waiting)
                        self.waiters.appendleft(waiting)
                        break
                self.condition.notify_all()


class FetchActivity:
    def __init__(self, fetch=fetch_play):
        self.fetch = fetch
        self.lock = threading.Lock()
        self.active = self.peak = self.calls = self.failures = 0

    def __call__(self, *args, **kwargs):
        with self.lock:
            self.active += 1
            self.calls += 1
            self.peak = max(self.peak, self.active)
        try:
            return self.fetch(*args, **kwargs)
        except Exception:
            with self.lock:
                self.failures += 1
            raise
        finally:
            with self.lock:
                self.active -= 1

    def snapshot(self):
        with self.lock:
            return {'active_fetches':self.active, 'peak_fetches':self.peak,
                    'fetch_calls':self.calls, 'fetch_exceptions':self.failures}


def run_lanes(count, rpc, run_lane, seconds):
    if type(count) is not int or not 1 <= count <= 100:
        raise ValueError('Expected 1–100 independent lanes')
    deadline = time.monotonic()+seconds
    host_rpc, fetch = SerializedRPC(rpc), FetchActivity()
    if os.environ.get('PLAY_CHECKPOINT_BATCHING') == '1':
        from .batched_rpc import BatchedRPC
        host_rpc = BatchedRPC(host_rpc)
    results, failures = [], {}
    print(json.dumps({'phase':'parallel_start','lanes':count,'host_requests_per_job':1,
                      'checkpoint_batching':hasattr(host_rpc,'snapshot')}),flush=True)
    with ThreadPoolExecutor(max_workers=count,thread_name_prefix='play') as pool:
        futures={pool.submit(run_lane,lane,host_rpc,fetch,deadline):lane for lane in range(count)}
        for future in as_completed(futures):
            lane=futures[future]
            try:
                results.append(future.result())
            except Exception as error:
                failures[lane]=type(error).__name__+': '+str(error)[:500]
                print(json.dumps({'phase':'parallel_lane_error','lane':lane,
                                  'error':failures[lane]}),flush=True)
            print(json.dumps({'phase':'parallel_lane_finished','lane':lane,**fetch.snapshot()}),flush=True)
    if failures:
        raise PendingWork('Parallel lanes retain unresolved work: '+json.dumps(failures))
    pages=sum(r['discovery_pages'] for r in results)
    phases=sorted({phase for r in results for phase in r['phases']})
    return {'state':'checkpointed' if pages or phases else 'complete',
            'discovery_pages':pages,'phases':phases,'parallelism':count,**fetch.snapshot(),
            **(host_rpc.snapshot() if hasattr(host_rpc,'snapshot') else {})}
