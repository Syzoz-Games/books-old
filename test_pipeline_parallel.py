import threading
import time
import unittest
from concurrent.futures import ThreadPoolExecutor
from unittest.mock import patch, Mock
from catalog_pipeline.parallel import FetchActivity, SerializedRPC, run_lanes
from catalog_pipeline import jobs
from catalog_pipeline.worker import PendingWork


class ParallelTests(unittest.TestCase):
    def test_durable_save_passes_waiting_claims_without_overlapping_connections(self):
        entered, release = threading.Event(), threading.Event()
        seen = []
        def rpc(payload, timeout):
            seen.append(payload['id'])
            if payload['id'] == 'active':
                entered.set()
                self.assertTrue(release.wait(5))
            return payload
        serial = SerializedRPC(rpc)
        payloads = [{'id':n,'action':'claim','provider':'google_play'} for n in range(10)]
        payloads += [{'id':'saved','action':'submit','provider':'google_play'}]
        with ThreadPoolExecutor(max_workers=12) as pool:
            first = pool.submit(serial, {'id':'active'}, 10)
            self.assertTrue(entered.wait(5))
            pending = []
            try:
                for count, payload in enumerate(payloads, 2):
                    pending.append(pool.submit(serial, payload, 10))
                    until = time.monotonic()+5
                    while time.monotonic() < until:
                        with serial.condition:queued = len(serial.waiters)
                        if queued == count:break
                        time.sleep(.001)
                    self.assertEqual(queued, count)
            finally:release.set()
            first.result()
            for future in pending:future.result()
        self.assertEqual(seen, ['active', 'saved', *range(10)])

    def test_release_checkpoints_get_bounded_turns_without_starving_bulk_or_overlapping(self):
        entered = threading.Event()
        release = threading.Event()
        seen = []
        active = peak = 0
        lock = threading.Lock()
        def rpc(payload, timeout):
            nonlocal active, peak
            with lock:
                active += 1
                peak = max(peak, active)
                seen.append(payload['id'])
            if payload['id'] == 'active':
                entered.set()
                self.assertTrue(release.wait(5))
            with lock:
                active -= 1
            return payload
        serial = SerializedRPC(rpc)
        bulk = [{'id': i, 'action': 'submit', 'provider': 'google_play'} for i in range(49)]
        regional = [{'id': 'release'+str(i), 'action': action, 'provider': 'google_play'}
                    for i, action in enumerate(('release-current', 'release-submit', 'release-current'))]
        with ThreadPoolExecutor(max_workers=60) as pool:
            first = pool.submit(serial, {'id': 'active'}, 10)
            self.assertTrue(entered.wait(5))
            pending = []
            try:
                for count, payload in enumerate(bulk+regional, 2):
                    pending.append(pool.submit(serial, payload, 10))
                    until = time.monotonic()+5
                    while time.monotonic() < until:
                        with serial.condition:
                            queued = len(serial.waiters)
                        if queued == count:
                            break
                        time.sleep(.001)
                    self.assertEqual(queued, count)
            finally:
                release.set()
            first.result()
            self.assertEqual([f.result() for f in pending], bulk+regional)
        self.assertEqual(seen[:7], ['active', 'release0', 0, 'release1', 1, 'release2', 2])
        self.assertEqual([n for n in seen if isinstance(n, int)], list(range(49)))
        self.assertEqual(peak, 1)

    def test_hundred_lanes_recover_busy_host_without_duplicate_saves(self):
        from catalog_pipeline.checkpoint_transport import CheckpointBusy
        from catalog_pipeline.worker import Worker
        attempts={};committed=[]
        def rpc(payload,timeout):
            batch=payload['batch'];attempts[batch]=attempts.get(batch,0)+1
            time.sleep(.002)
            if attempts[batch]<3:raise CheckpointBusy('busy')
            committed.append(batch)
            return {'state':'committed','batch':batch}
        serial=SerializedRPC(rpc)
        def lane(n):
            worker=Worker(1,serial,sleep=lambda seconds:time.sleep(.01))
            payload={'batch':n,'lease_token':str(n)}
            return worker.request(payload,time.monotonic()+10)
        with ThreadPoolExecutor(max_workers=100) as pool:
            replies=list(pool.map(lane,range(100)))
        self.assertEqual(sorted(committed),list(range(100)))
        self.assertEqual([r['batch'] for r in replies],list(range(100)))
        self.assertEqual(set(attempts.values()),{3})

    def test_drained_claims_coalesce_briefly_but_leases_never_do(self):
        rpc=Mock(return_value={'state':'drained'})
        serial=SerializedRPC(rpc)
        payload={'action':'claim','cycle':1,'provider':'google_play'}
        for _ in range(100):self.assertEqual(serial(payload,1),{'state':'drained'})
        rpc.assert_called_once()
        serial.drained[(1,'google_play')]=0
        rpc.return_value={'state':'claimed','batch':1}
        serial(payload,1);serial(payload,1)
        self.assertEqual(rpc.call_count,3)

    def test_busy_request_does_not_hold_up_other_lanes(self):
        from catalog_pipeline.checkpoint_transport import CheckpointBusy
        def rpc(payload,timeout):
            if payload==1:raise CheckpointBusy('busy')
            return payload
        serial=SerializedRPC(rpc)
        with self.assertRaises(CheckpointBusy):serial(1,1)
        with patch('catalog_pipeline.parallel.time.sleep',side_effect=AssertionError('Duplicate job-wide cooldown')):
            self.assertEqual(serial(2,1),2)

    def test_fifty_and_hundred_requests_are_actually_concurrent(self):
        for count in (50,100):
            with self.subTest(count=count):
                barrier=threading.Barrier(count)
                def fetch(*args,**kwargs):
                    barrier.wait(timeout=10)
                    return {},{}
                tracker=FetchActivity(fetch)
                with ThreadPoolExecutor(max_workers=count) as pool:
                    list(pool.map(lambda n:tracker([str(n)]),range(count)))
                self.assertEqual(tracker.snapshot(),{'active_fetches':0,'peak_fetches':count,'fetch_calls':count,'fetch_exceptions':0})

    def test_host_requests_serialize_without_changing_payloads(self):
        active=peak=0;lock=threading.Lock();seen=[]
        def rpc(payload,timeout):
            nonlocal active,peak
            with lock:active+=1;peak=max(peak,active)
            time.sleep(.002)
            with lock:seen.append(payload);active-=1
            return payload
        serial=SerializedRPC(rpc)
        payloads=[{'batch':n,'lease_token':str(n)} for n in range(50)]
        with ThreadPoolExecutor(max_workers=50) as pool:
            result=list(pool.map(lambda p:serial(p,10),payloads))
        self.assertEqual(result,payloads);self.assertEqual(peak,1)
        self.assertEqual(sorted(p['batch'] for p in seen),list(range(50)))

    def test_timed_out_waiter_does_not_block_later_requests(self):
        entered=threading.Event();release=threading.Event()
        def rpc(p,timeout):
            if p==1:entered.set();release.wait(5)
            return p
        serial=SerializedRPC(rpc)
        with ThreadPoolExecutor(max_workers=2) as pool:
            first=pool.submit(serial,1,5);self.assertTrue(entered.wait(5))
            with self.assertRaises(OSError):serial(2,.01)
            release.set();self.assertEqual(first.result(),1)
        self.assertEqual(serial(3,1),3)

    def test_failure_does_not_cancel_successful_neighbors(self):
        done=[]
        def lane(n,*args):
            done.append(n)
            if n==0:raise OSError('provider failed')
            return {'discovery_pages':0,'phases':[]}
        with patch('builtins.print'):
            with self.assertRaisesRegex(PendingWork,'provider failed'):run_lanes(50,None,lane,120)
        self.assertEqual(sorted(done),list(range(50)))

    def test_every_page_assigned_once_across_sixty_jobs_and_fifty_lanes(self):
        pages=88105
        seen=[p for slot in range(60) for lane in range(50)
              for p in range(slot+60*lane,pages,60*50)]
        self.assertEqual(sorted(seen),list(range(pages)))

    def test_real_job_path_uses_independent_lanes_and_binds_once(self):
        seen=[];lock=threading.Lock();instances=[]
        def discovery(*args,**kwargs):
            d=Mock()
            def page(plan,n,deadline):
                with lock:seen.append(n)
                return {'page':n}
            d.run_page.side_effect=page;instances.append(d);return d
        def worker(*args,**kwargs):
            w=Mock();w.run.return_value={'state':'drained'};return w
        with patch.dict('os.environ',{'PLAY_REQUEST_PARALLELISM':'50'}),patch.object(jobs,'bind_run') as bind,patch.object(jobs,'read_plan',return_value={'discovery':{'pages':3100}}),patch.object(jobs,'PlayDiscovery',side_effect=discovery),patch.object(jobs,'Worker',side_effect=worker),patch('builtins.print'):
            result=jobs.work(1,'google_play',3,120)
        bind.assert_called_once();self.assertEqual(len(instances),50)
        self.assertEqual(sorted(seen),list(range(3,3100,60)))
        self.assertEqual(result['state'],'complete')


if __name__=='__main__':unittest.main()
