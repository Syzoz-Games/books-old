"""Offline temporary journals: parallel claims, discovery, ranking and resume."""
import os, tempfile, threading, unittest
from pathlib import Path
from contextlib import nullcontext
from unittest.mock import patch, Mock
from catalog_pipeline import jobs
from catalog_pipeline.artifact_rpc import ArtifactRPC
from catalog_pipeline.worker import PendingWork

class CollectorParallelTests(unittest.TestCase):
 def exercise(self, provider, lanes, fail=False):
  with tempfile.TemporaryDirectory(prefix='catalog-parallel-') as directory:
   base={'schema':2,'cycle':1,'provider':provider}
   claims=[{**base,'state':'claimed','batch':60*i,'lease_token':str(i),'packages':[f'steam:{i+1}']} for i in range(12)]
   rpc=ArtifactRPC(Path(directory)/'journal.sqlite',{'cycle':1,'provider':provider,'slot':0,'claims':claims})
   barrier=threading.Barrier(lanes);seen=[];lock=threading.Lock();builds=[]
   class Worker:
    pending_payload=None
    def __init__(self,*args,**kw): self.rpc=args[1]
    def run(self,seconds):
     barrier.wait(timeout=10)
     while True:
      c=self.rpc({**base,'action':'claim'},20)
      if c['state']=='drained':return c
      self.rpc({**base,'action':'submit','batch':c['batch'],'lease_token':c['lease_token'],'records':[]},20)
   class Discovery:
    def __init__(self,*args,**kw): self.rpc=args[1]
    def run_page(self,plan,n,deadline):
     if fail and n==60:raise RuntimeError('injected failure')
     with lock:seen.append(n)
     self.rpc({**base,'action':'discovery-page','page':n,'total':0,'content_hash':str(n)},20)
     return {'page':n}
   def build():
    b=Mock();builds.append(b);return b
   env={'PLAY_REQUEST_PARALLELISM':str(lanes),'STEAM_REQUEST_PARALLELISM':str(lanes),'PLAY_CHECKPOINT_BATCHING':'0'}
   with patch.dict(os.environ,env),patch.object(jobs,'rpc',rpc),patch.object(jobs,'bind_run'),patch.object(jobs,'read_plan',return_value={'tags':{},'discovery':{'pages':601}}),patch.object(jobs,'SteamWorker',Worker),patch.object(jobs,'Worker',Worker),patch.object(jobs,'SteamDiscovery',Discovery),patch.object(jobs,'PlayDiscovery',Discovery),patch.object(jobs,'ListingStatus',side_effect=lambda *_:nullcontext(None)),patch('catalog_pipeline.steam_enrichment.PublicBuilds',side_effect=build),patch.object(jobs.steam_rankings,'worker') as rankings,patch('builtins.print'):
    if fail:
     with self.assertRaises(PendingWork):jobs.work(1,provider,0,120,rankings_external=True)
     with self.assertRaises(ValueError):rpc.export(Path(directory)/'out.jsonl',601)
    else:
     result=jobs.work(1,provider,0,120,rankings_external=True)
     self.assertEqual(result['state'],'complete');rpc.export(Path(directory)/'out.jsonl',601)
     self.assertEqual(sorted(seen),list(range(0,601,60)))
     self.assertEqual(rpc.db.execute("select count(*) from claims where state='staged'").fetchone()[0],12)
    rankings.assert_not_called()
   for b in builds:b.close.assert_called_once()
   rpc.db.close()
 def test_play_100_lanes_real_temp_journal(self):self.exercise('google_play',100)
 def test_steam_3_lanes_real_temp_journal(self):self.exercise('steam',3)
 def test_steam_failure_cannot_publish_partial_results(self):self.exercise('steam',3,True)
if __name__=='__main__':unittest.main()
