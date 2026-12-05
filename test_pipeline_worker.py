import copy
import unittest
from http.client import IncompleteRead
from catalog_pipeline.worker import Worker, PendingWork


class WorkerTests(unittest.TestCase):
    def test_only_confirmed_capacity_retries_yield_checkpoint_wait(self):
        from catalog_pipeline.checkpoint_transport import CheckpointCapacityBusy, CheckpointBusy
        from catalog_pipeline.worker import CheckpointWait
        for error_type in (CheckpointCapacityBusy, CheckpointBusy, OSError):
            self.now=0
            def rpc(*args):raise error_type('temporary')
            with self.assertRaises(PendingWork) as caught:self.worker(rpc=rpc).request({'action':'claim'},10)
            self.assertEqual(isinstance(caught.exception,CheckpointWait),error_type is CheckpointCapacityBusy)

    def test_interrupted_host_request_has_distinct_retryable_type(self):
        from catalog_pipeline.worker import CheckpointUnavailable
        def rpc(*args):raise OSError('connection interrupted')
        with self.assertRaises(CheckpointUnavailable):
            self.worker(rpc=rpc).request({'action':'discovery-submit'},10)

    def test_rejected_host_payload_is_not_a_transport_retry(self):
        def rpc(*args):raise RuntimeError('Catalog checkpoint rejected request (HTTP 422)')
        with self.assertRaisesRegex(RuntimeError,'HTTP 422'):
            self.worker(rpc=rpc).request({'action':'discovery-submit'},10)
        self.assertEqual(self.now,0)

    def setUp(self):
        self.now = 0
        self.calls = []
        self.claim = {'state': 'claimed', 'cycle': 7, 'provider': 'google_play',
                      'batch': 12, 'lease_token': 'a' * 64,
                      'games': [{'package': 'com.example.a'}, {'package': 'com.example.b'}]}
        self.claimed = False
    def sleep(self, n):
        self.now += n
    def fetch(self, packages, timeout):
        return {p: {'play': {'package': p, 'checked_at': 123}} for p in packages}, {}
    def rpc(self, request, timeout):
        self.calls.append(copy.deepcopy(request))
        if request['action'] == 'claim':
            if self.claimed:
                return {'state': 'drained'}
            self.claimed = True
            return self.claim
        return {'state': 'committed', 'cycle': 7, 'batch': 12}
    def worker(self, rpc=None, fetch=None):
        return Worker(7, rpc or self.rpc, fetch or self.fetch, lambda: self.now, self.sleep)
    def test_server_deferred_records_are_reported(self):
        def rpc(request, timeout):
            result = self.rpc(request, timeout)
            if request['action'] == 'submit':
                result['result'] = {'deferred_observations': 1}
            return result
        result = self.worker(rpc=rpc).run()
        self.assertEqual(result['deferred_observations'], 1)
        self.assertEqual(self.calls[1]['deferred'], {})

    def test_capacity_busy_retries_identical_payload_with_steady_wait(self):
        from catalog_pipeline.checkpoint_transport import CheckpointBusy
        from unittest.mock import patch
        tries = []
        def rpc(request, timeout):
            if request['action'] == 'submit':
                tries.append(copy.deepcopy(request))
                if len(tries) < 4:
                    raise CheckpointBusy('busy')
            return self.rpc(request, timeout)
        with patch('catalog_pipeline.worker.random.uniform', return_value=3):
            result = self.worker(rpc=rpc).run()
        self.assertEqual(result['batches_submitted'], 1)
        self.assertEqual(self.now, 9)
        self.assertTrue(all(row == tries[0] for row in tries))

    def test_durable_acceptance_is_not_counted_as_commit(self):
        def rpc(request, timeout):
            result = self.rpc(request, timeout)
            if request['action'] == 'submit':
                return {'state': 'queued', 'cycle': 7, 'batch': 12, 'queue_id': 99}
            return result
        result = self.worker(rpc=rpc).run()
        self.assertEqual(result['batches_submitted'], 0)
        self.assertEqual(result['batches_queued'], 1)
        self.assertTrue(self.calls[1]['async_accept'])

    def test_queued_receipt_requires_durable_identity(self):
        def rpc(request, timeout):
            result = self.rpc(request, timeout)
            if request['action'] == 'submit':
                return {'state': 'queued', 'cycle': 7, 'batch': 12}
            return result
        with self.assertRaisesRegex(RuntimeError, 'durable acceptance'):
            self.worker(rpc=rpc).run()

    def test_complete_batch(self):
        self.assertEqual(self.worker().run()['batches_submitted'], 1)
        self.assertEqual(len(self.calls[1]['records']), 2)
    def test_invalid_legacy_identity_is_audited_without_poisoning_batch(self):
        bad='com.TV.football.livescores.fixtures.'
        self.claim['games'][0]['package']=bad
        def fetch(packages,timeout):
            self.assertEqual(packages,['com.example.b'])
            return self.fetch(packages,timeout)
        result=self.worker(fetch=fetch).run()
        self.assertEqual(result['deferred_observations'],1)
        self.assertEqual(self.calls[1]['deferred'][bad]['code'],'invalid_saved_identity')
        self.assertEqual(list(self.calls[1]['records']),['com.example.b'])
    def test_all_invalid_legacy_identities_need_no_network_or_removal(self):
        self.claim['games']=[{'package':'bad.'}]
        def fetch(*args,**kwargs):
            self.fail('Invalid identity reached provider')
        self.worker(fetch=fetch).run()
        self.assertEqual(self.calls[1]['records'],{})
        self.assertEqual(self.calls[1]['deferred']['bad.']['code'],'invalid_saved_identity')
    def test_lost_receipt_retries_identical_payload(self):
        def rpc(request, timeout):
            result = self.rpc(request, timeout)
            if request['action'] == 'submit' and sum(c['action'] == 'submit' for c in self.calls) == 1:
                raise OSError('response lost after commit')
            return result
        self.worker(rpc).run()
        submits = [c for c in self.calls if c['action'] == 'submit']
        self.assertEqual(len(submits), 2)
        self.assertEqual(submits[0], submits[1])
    def test_expired_slice_replays_saved_payload_before_claiming_or_fetching_again(self):
        from catalog_pipeline.worker import CheckpointWait
        from catalog_pipeline.checkpoint_transport import CheckpointCapacityBusy
        blocked = True
        fetches = []
        def fetch(packages, timeout):
            fetches.append(list(packages))
            return self.fetch(packages, timeout)
        def rpc(request, timeout):
            result = self.rpc(request, timeout)
            if request['action'] == 'submit' and blocked:
                raise CheckpointCapacityBusy('intake busy')
            return result
        worker = self.worker(rpc=rpc, fetch=fetch)
        with self.assertRaisesRegex(CheckpointWait, 'for submit'):
            worker.run(180)
        payload = copy.deepcopy(worker.pending_payload)
        self.assertIsNotNone(payload)
        blocked = False
        result = worker.run(180)
        self.assertEqual(result['batches_submitted'], 1)
        self.assertEqual(len(fetches), 1)
        submits = [c for c in self.calls if c['action'] == 'submit']
        self.assertTrue(all(c == payload for c in submits))
        self.assertIsNone(worker.pending_payload)
        self.assertIsNone(worker.pending_claim)
        self.assertEqual([c['action'] for c in self.calls].count('claim'), 2)

    def test_claim_survives_provider_slice_deadline(self):
        def fetch(packages, timeout):
            self.now += 150
            return {}, {p:'temporary' for p in packages}
        worker = self.worker(fetch=fetch)
        with self.assertRaises(PendingWork):worker.run(180)
        self.assertEqual(worker.pending_claim['batch'], 12)
        worker.fetch = self.fetch
        self.assertEqual(worker.run(180)['batches_submitted'], 1)
        self.assertEqual([c['action'] for c in self.calls], ['claim', 'submit', 'claim'])

    def test_superseded_batch_does_not_kill_lane_or_count_as_saved(self):
        from catalog_pipeline.checkpoint_transport import CheckpointLeaseSuperseded
        def rpc(request, timeout):
            result = self.rpc(request, timeout)
            if request['action'] == 'submit':raise CheckpointLeaseSuperseded('reassigned')
            return result
        worker = self.worker(rpc=rpc)
        result = worker.run(180)
        self.assertEqual(result['state'], 'drained')
        self.assertEqual(result['batches_submitted'], 0)
        self.assertEqual(result['batches_queued'], 0)
        self.assertIsNone(worker.pending_payload)
        self.assertIsNone(worker.pending_claim)
        self.assertEqual([c['action'] for c in self.calls], ['claim', 'submit', 'claim'])
    def test_partial_provider_retries_only_missing(self):
        reads = []
        def fetch(packages, timeout):
            reads.append(packages)
            if len(reads) == 1:
                return {'com.example.a': {'play': {'package': 'com.example.a'}}}, {'com.example.b': 'temporary'}
            return self.fetch(packages, timeout)
        self.worker(fetch=fetch).run()
        self.assertEqual(reads[1], ['com.example.b'])
    def test_unresolved_not_submitted(self):
        def fetch(packages, timeout):
            return {}, {p: 'timeout' for p in packages}
        with self.assertRaises(PendingWork):
            self.worker(fetch=fetch).run()
        self.assertEqual([c['action'] for c in self.calls], ['claim'])
    def test_truncated_http_response_retries_before_submit(self):
        reads = []
        def fetch(packages, timeout):
            reads.append(list(packages))
            if len(reads) == 1:
                raise IncompleteRead(b'partial response')
            return self.fetch(packages, timeout)
        result = self.worker(fetch=fetch).run()
        self.assertEqual(reads, [['com.example.a', 'com.example.b']] * 2)
        self.assertEqual(result['batches_submitted'], 1)
        self.assertEqual(len(self.calls[1]['records']), 2)

    def test_repeated_truncated_response_keeps_lease_pending(self):
        reads = []
        def fetch(packages, timeout):
            reads.append(list(packages))
            raise IncompleteRead(b'partial response')
        with self.assertRaises(PendingWork):
            self.worker(fetch=fetch).run()
        self.assertEqual(len(reads), 3)
        self.assertEqual([c['action'] for c in self.calls], ['claim'])

    def test_individual_failed_read_keeps_success_and_audits_missing(self):
        def fetch(packages, timeout):
            found = {'com.example.a': {'play': {'package':'com.example.a'}}} if 'com.example.a' in packages else {}
            return found, {'com.example.b':'timeout'}
        result = self.worker(fetch=fetch).run()
        submit = next(c for c in self.calls if c['action']=='submit')
        self.assertEqual(list(submit['records']), ['com.example.a'])
        self.assertEqual(submit['deferred']['com.example.b']['code'], 'provider_read_failed')
        self.assertEqual(result['deferred_observations'], 1)
    def test_verified_non_game_does_not_poison_whole_claim(self):
        def fetch(packages, timeout):
            return {}, {p:{'code':'play_non_game_category','category':'TOOLS'} for p in packages}
        result=self.worker(fetch=fetch).run()
        submit=next(c for c in self.calls if c['action']=='submit')
        self.assertFalse(submit['records'])
        self.assertEqual(result['deferred_observations'],2)
    def test_steam_alias_metadata_survives_refresh_submission(self):
        from catalog_pipeline.steam_worker import SteamWorker
        from test_pipeline_steam import fixture
        self.claim['provider']='steam';self.claim['games']=[{'package':'steam:10'}]
        item={**fixture(),'appid':20,'store_url_path':'app/20/Canonical'}
        def rpc(request,timeout):
            if request['action']=='status':return {'batches':{'leased':0}}
            return self.rpc(request,timeout)
        worker=SteamWorker(7,rpc,fetch_items_fn=lambda *a,**k:{10:item},clock=lambda:self.now,sleep=self.sleep)
        worker.run()
        submit=next(c for c in self.calls if c['action']=='submit')
        self.assertEqual(submit['deferred']['steam:10']['canonical_appid'],20)
        self.assertEqual(submit['deferred']['steam:10']['store_url_path'],'app/20/Canonical')
        self.assertFalse(submit['records'])

    def test_invalid_receipt_is_failure(self):
        def rpc(request, timeout):
            result = self.rpc(request, timeout)
            return {'state': 'ok'} if request['action'] == 'submit' else result
        with self.assertRaisesRegex(RuntimeError, 'receipt'):
            self.worker(rpc).run()
    def test_paused_is_not_success(self):
        with self.assertRaises(PendingWork):
            self.worker(rpc=lambda *_: {'state': 'paused'}).run()
    def test_wrong_cycle_rejected(self):
        self.claim['cycle'] = 8
        with self.assertRaisesRegex(RuntimeError, 'claim'):
            self.worker().run()
    def test_unsolicited_provider_identity_rejected(self):
        with self.assertRaisesRegex(RuntimeError, 'coverage'):
            self.worker(fetch=lambda *_args, **_kw: ({'com.other.game': {}}, {})).run()


if __name__ == '__main__':
    unittest.main()
