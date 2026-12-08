import json
from pathlib import Path
import tempfile
import unittest

from catalog_pipeline.artifact_rpc import ArtifactRPC


class ArtifactJournalTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.path = Path(self.temp.name)/'journal.sqlite'
        self.assignment = {'cycle': 56, 'provider': 'google_play', 'slot': 0,
                           'claims': [{'cycle':56, 'provider':'google_play', 'state':'claimed',
                                       'batch':42, 'lease_token':'a'*64, 'games':[{'package':'com.example.game'}]}],
                           'retries': []}
        self.rpc = ArtifactRPC(self.path, self.assignment, ['com.example.game'])

    def tearDown(self):
        self.rpc.close()
        self.temp.cleanup()

    def call(self, action, **fields):
        return self.rpc({'schema':2, 'cycle':56, 'provider':'google_play', 'action':action, **fields})

    def submit(self, **fields):
        return self.call('submit', batch=42, lease_token='a'*64, records={}, **fields)

    def test_interruption_reclaims_fetch_but_not_staged_result(self):
        self.assertEqual(self.call('claim')['batch'],42)
        self.rpc.close()
        self.rpc = ArtifactRPC(self.path,self.assignment)
        self.assertEqual(self.call('claim')['batch'],42)
        self.assertEqual(self.submit()['state'],'staged')
        self.rpc.close()
        self.rpc = ArtifactRPC(self.path,self.assignment)
        self.assertEqual(self.call('claim')['state'],'drained')
        self.assertFalse(self.call('status')['ready'])
        self.assertEqual(self.submit()['state'],'staged')
        self.assertEqual(self.rpc.db.execute('SELECT COUNT(*) FROM journal').fetchone()[0],1)

    def test_conflicting_batch_replay_rejected(self):
        self.call('claim')
        self.submit()
        with self.assertRaisesRegex(ValueError,'Conflicting'):
            self.submit(deferred={'com.example.game':{'code':'provider_read_failed'}})

    def test_export_refuses_unfinished_work(self):
        with self.assertRaisesRegex(ValueError,'unfinished'):
            self.rpc.export(Path(self.temp.name)/'out.jsonl',0)
        self.call('claim'); self.submit()
        with self.assertRaisesRegex(ValueError,'unfinished'):
            self.rpc.export(Path(self.temp.name)/'out.jsonl',1)

    def test_discovery_atomic_sequence_and_export(self):
        self.call('claim'); self.submit()
        self.call('discovery-page',page=0,content_hash='b'*64,total=1,packages=['com.example.game'])
        with self.assertRaisesRegex(ValueError,'Noncontiguous'):
            self.call('discovery-submit',page=0,offset=1,packages=['com.example.game'],records={})
        reply=self.call('discovery-submit',page=0,offset=0,packages=['com.example.game'],records={})
        self.assertEqual(reply['processed'],1)
        self.assertEqual(self.call('discovery-submit',page=0,offset=0,packages=['com.example.game'],records={}),reply)
        output=Path(self.temp.name)/'out.jsonl'
        manifest=self.rpc.export(output,1)
        self.assertEqual(manifest['state'],'collected')
        self.assertEqual(manifest['commands'],3)
        events=[json.loads(line) for line in output.read_text().splitlines()]
        self.assertEqual([e['seq'] for e in events],[1,2,3])

    def test_other_worker_page_cannot_be_recorded(self):
        with self.assertRaisesRegex(ValueError,'another worker'):
            self.call('discovery-page',page=1,content_hash='b'*64,total=0)

    def test_other_cycle_cannot_reuse_journal(self):
        self.rpc.close()
        with self.assertRaisesRegex(ValueError,'another assignment'):
            ArtifactRPC(self.path,{**self.assignment,'cycle':57})
        self.rpc=ArtifactRPC(self.path,self.assignment)


if __name__=='__main__':
    unittest.main()
