import copy
import json
import threading
import time
import unittest
from concurrent.futures import ThreadPoolExecutor
from unittest.mock import patch

from catalog_pipeline.batched_rpc import BatchedRPC
from catalog_pipeline.checkpoint_transport import CheckpointCapacityBusy
from catalog_pipeline.parallel import SerializedRPC, FetchActivity


def request(n, action='discovery-page'):
    return {'schema': 2, 'cycle': 47, 'provider': 'google_play', 'action': action, 'page': n}


class BatchTests(unittest.TestCase):
    def test_busy_packet_preserves_parallel_fetch_wave_and_payload(self):
        packets=[]
        def server(payload,timeout):
            packets.append(copy.deepcopy(payload))
            if len(packets)<=2:raise CheckpointCapacityBusy('writer busy')
            return self.server(payload,timeout)
        rpc=BatchedRPC(SerializedRPC(server),retry_delay=lambda:.01)
        fetch=FetchActivity(lambda *a,**k:time.sleep(.15));start=threading.Barrier(100)
        def lane(n):
            start.wait(5);reply=rpc(request(n),5);fetch([str(n)]);return reply
        with ThreadPoolExecutor(max_workers=100) as pool:rows=list(pool.map(lane,range(100)))
        self.assertEqual([r['page'] for r in rows],list(range(100)))
        self.assertEqual(len(packets),3)
        self.assertEqual(packets[0],packets[1]);self.assertEqual(packets[1],packets[2])
        self.assertGreaterEqual(fetch.snapshot()['peak_fetches'],50)
        self.assertEqual(rpc.snapshot()['checkpoint_batch_capacity_retries'],2)

    def test_busy_batch_respects_original_deadlines(self):
        def server(*args):raise CheckpointCapacityBusy('writer busy')
        rpc=BatchedRPC(server,gather_seconds=.01,retry_delay=lambda:.01)
        started=time.monotonic()
        def lane(n):
            with self.assertRaises(CheckpointCapacityBusy):rpc(request(n),.15)
        with ThreadPoolExecutor(max_workers=2) as pool:list(pool.map(lane,range(2)))
        self.assertLess(time.monotonic()-started,.5)

    def server(self, payload, timeout):
        if payload['action'] != 'checkpoint-batch':
            return {'page': payload['page']}
        return {'schema': 2, 'results': [
            {'index': i, 'status': 'ok', 'reply': {'page': r['page']}}
            for i, r in enumerate(payload['requests'])]}

    def test_hundred_lanes_release_provider_fetches_together(self):
        calls=[];active=peak=0;lock=threading.Lock()
        def server(payload, timeout):
            nonlocal active,peak
            with lock:active+=1;peak=max(peak,active);calls.append(copy.deepcopy(payload))
            time.sleep(.02)
            reply=self.server(payload,timeout)
            with lock:active-=1
            return reply
        rpc=BatchedRPC(SerializedRPC(server))
        # The provider work is deliberately independent of a barrier. Host
        # coalescing must release enough real callers to overlap their I/O.
        fetch=FetchActivity(lambda *a,**k:time.sleep(.15))
        start=threading.Barrier(100)
        def lane(n):
            start.wait(5)
            reply=rpc(request(n),5)
            fetch([str(n)])
            return reply
        with ThreadPoolExecutor(max_workers=100) as pool:
            replies=list(pool.map(lane,range(100)))
        self.assertEqual([r['page'] for r in replies],list(range(100)))
        self.assertEqual(peak,1)
        self.assertLessEqual(len(calls),2)
        self.assertGreaterEqual(fetch.snapshot()['peak_fetches'],50)
        self.assertGreaterEqual(rpc.snapshot()['max_checkpoint_batch'],50)

    def test_failed_member_does_not_discard_neighbors(self):
        def server(payload, timeout):
            result=self.server(payload,timeout)
            for row in result.get('results',[]):
                n=row['reply']['page']
                if n in (3,4,5):
                    row.pop('reply');row['status']={3:'busy',4:'rejected',5:'unavailable'}[n]
            return result
        rpc=BatchedRPC(server)
        def lane(n):
            try:return rpc(request(n),5)
            except Exception as e:return type(e)
        with ThreadPoolExecutor(max_workers=10) as pool:rows=list(pool.map(lane,range(10)))
        self.assertEqual(rows[3:6],[CheckpointCapacityBusy,RuntimeError,OSError])
        self.assertEqual(rows[9],{'page':9})

    def test_lost_batch_receipt_replays_exact_items_without_double_writes(self):
        committed={};attempts=[];lost=True;lock=threading.Lock()
        def server(payload,timeout):
            nonlocal lost
            items=payload['requests'] if payload['action']=='checkpoint-batch' else [payload]
            with lock:
                for item in items:
                    n=item['page'];attempts.append(copy.deepcopy(item))
                    if n in committed:self.assertEqual(committed[n],item)
                    else:committed[n]=copy.deepcopy(item)
                if lost:lost=False;raise OSError('reply lost after commit')
            return self.server(payload,timeout)
        rpc=BatchedRPC(server)
        def lane(n):
            payload=request(n,'discovery-submit')
            for _ in range(3):
                try:return rpc(payload,5)
                except OSError:pass
            self.fail('Replay did not recover')
        with ThreadPoolExecutor(max_workers=20) as pool:rows=list(pool.map(lane,range(20)))
        self.assertEqual(len(committed),20);self.assertGreater(len(attempts),20)
        self.assertEqual([r['page'] for r in rows],list(range(20)))

    def test_mutation_count_and_wire_bounds(self):
        batches=[]
        def server(payload,timeout):
            batches.append(payload.get('requests',[payload]))
            return self.server(payload,timeout)
        rpc=BatchedRPC(server)
        with patch('catalog_pipeline.batched_rpc.MAX_BYTES',350):
            with ThreadPoolExecutor(max_workers=25) as pool:
                list(pool.map(lambda n:rpc(request(n,'discovery-submit'),5),range(25)))
        self.assertTrue(all(len(json.dumps(b,separators=(',',':')).encode())<=351 for b in batches))
        batches.clear()
        with ThreadPoolExecutor(max_workers=25) as pool:
            list(pool.map(lambda n:rpc(request(n,'discovery-submit'),5),range(25)))
        self.assertTrue(all(len(b)<=10 for b in batches))

    def test_claims_keep_existing_nonbatched_lease_transport(self):
        seen=[]
        rpc=BatchedRPC(lambda p,t:seen.append(p) or {'state':'claimed','batch':1})
        payload=request(1,'claim')
        self.assertEqual(rpc(payload,5)['state'],'claimed')
        self.assertEqual(seen,[payload])

    def test_expired_waiter_does_not_block_later_batches(self):
        entered=threading.Event();release=threading.Event()
        def server(payload,timeout):
            entered.set();release.wait(5)
            return self.server(payload,timeout)
        rpc=BatchedRPC(server,gather_seconds=.01)
        with ThreadPoolExecutor(max_workers=2) as pool:
            first=pool.submit(rpc,request(1),5)
            self.assertTrue(entered.wait(5))
            with self.assertRaises(CheckpointCapacityBusy):rpc(request(2),.02)
            release.set();self.assertEqual(first.result(),{'page':1})
        self.assertEqual(rpc(request(3),5),{'page':3})

    def test_duplicate_receipt_indexes_are_rejected(self):
        rpc=BatchedRPC(lambda p,t:{'schema':2,'results':[{'index':0,'status':'ok','reply':{}}]*2})
        def lane(n):
            with self.assertRaisesRegex(RuntimeError,'receipt'):rpc(request(n),5)
        with ThreadPoolExecutor(max_workers=2) as pool:list(pool.map(lane,range(2)))

    def test_real_job_discovery_path_batches_host_calls_and_completes_all_pages(self):
        from catalog_pipeline import jobs
        saved=[];transport_calls=[]
        def execute(payload):
            action=payload['action']
            if action=='claim':return {'state':'drained'}
            if action=='discovery-pages-current':return {'pages':[]}
            if action=='discovery-page':return {'processed':0,'total':1,'known_offset':0,'known':[]}
            if action=='discovery-submit':saved.append(payload['page']);return {'processed':1}
            self.fail(action)
        def server(payload,timeout):
            transport_calls.append(payload)
            time.sleep(.02)
            if payload['action']=='checkpoint-batch':
                return {'schema':2,'results':[{'index':i,'status':'ok','reply':execute(p)} for i,p in enumerate(payload['requests'])]}
            return execute(payload)
        def fetch(packages,**kwargs):
            time.sleep(.15)
            return {p:{'availability':'excluded','evidence':'play_rpc_not_found'} for p in packages},{}
        tracker=FetchActivity(fetch)
        plan={'discovery':{'pages':6000,'snapshot':'test'}}
        with patch.dict('os.environ',{'PLAY_REQUEST_PARALLELISM':'100','PLAY_CHECKPOINT_BATCHING':'1'}),patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value=plan),patch.object(jobs,'rpc',side_effect=server),patch('catalog_pipeline.parallel.FetchActivity',return_value=tracker),patch('catalog_pipeline.discovery.sitemap_url',side_effect=lambda tag,n,total:str(n)),patch('catalog_pipeline.discovery.sitemap',side_effect=lambda url,**kw:([f'com.example.p{url}'],None)),patch('builtins.print'):
            result=jobs.work(47,'google_play',0,120)
        self.assertEqual(result['state'],'complete')
        self.assertEqual(sorted(saved),list(range(0,6000,60)))
        self.assertGreaterEqual(result['peak_fetches'],50)
        self.assertGreaterEqual(result['max_checkpoint_batch'],50)
        self.assertLess(len(transport_calls),25)


if __name__=='__main__':unittest.main()
