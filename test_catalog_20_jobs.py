import json,os,tempfile,unittest
from pathlib import Path
from unittest.mock import Mock,patch
import yaml
from host.artifact_repair_control import original_failed_slots,verify_repair_jobs
ROOT=Path(__file__).parent
class TwentyJobsTests(unittest.TestCase):
 def test_both_workflows_cover_every_partition_once(self):
  for provider in ('google_play','steam'):
   doc=yaml.safe_load((ROOT/f'.github/workflows/catalog-artifact-{provider}.yml').read_text())
   job=doc['jobs']['workers'];matrix=job['strategy']['matrix']['include']
   self.assertEqual(len(matrix),20);self.assertEqual(job['strategy']['max-parallel'],20)
   self.assertEqual(sorted(row[k] for row in matrix for k in ('first','second','third')),list(range(60)))
   actions=[s for s in job['steps'] if s.get('uses')=='./.github/actions/catalog-partition']
   self.assertEqual(len(actions),3)
   self.assertEqual([s['with']['slot'] for s in actions],['${{ matrix.'+k+' }}' for k in ('first','second','third')])
 def test_failed_partition_does_not_skip_siblings_or_hide_failure(self):
  for name in ('catalog-artifact-google_play.yml','catalog-artifact-steam.yml','catalog-artifact-repair.yml'):
   doc=yaml.safe_load((ROOT/'.github/workflows'/name).read_text())
   steps=doc['jobs']['workers']['steps'];parts=[s for s in steps if s.get('uses')=='./.github/actions/catalog-partition']
   self.assertTrue(all(s.get('continue-on-error') is True for s in parts))
   final=next(s for s in steps if s.get('name')=='Require every assigned partition to succeed')
   self.assertEqual(set(final['env']),{'FIRST','SECOND','THIRD'})
   import subprocess
   for outcomes,expected in [(('success','success','success'),0),(('failure','success','success'),1),(('success','failure','success'),1),(('skipped','success','failure'),1)]:
    result=subprocess.run(['bash','-c',final['run']],env={**os.environ,**dict(zip(('FIRST','SECOND','THIRD'),outcomes))},capture_output=True)
    self.assertEqual(result.returncode,expected)
 def test_repair_matrix_is_bounded_and_exact(self):
  doc=yaml.safe_load((ROOT/'.github/workflows/catalog-artifact-repair.yml').read_text())
  script=doc['jobs']['validate']['steps'][0]['run'].split("python - <<'PYTHON'\n",1)[1].rsplit('PYTHON',1)[0]
  for slots in (list(range(60)),[0,20,40],[19,34,52],[59]):
   with tempfile.TemporaryDirectory() as d,patch.dict(os.environ,REPAIR_SLOTS=json.dumps(slots),PIPELINE_CYCLE='60',PROVIDER='steam',INPUT_TAG='catalog-input-60-steam',GITHUB_OUTPUT=d+'/out'):
    exec(compile(script,'matrix','exec'),{})
    matrix=json.loads(Path(d+'/out').read_text().split('=',1)[1]);self.assertLessEqual(len(matrix),20)
    self.assertEqual(sorted(x[k] for x in matrix for k in ('first','second','third') if x[k]>=0),slots)
 def test_partial_worker_failure_preserves_published_partition(self):
  jobs=[dict(name='prepare',status='completed',conclusion='success')]+[dict(name=f'google_play worker {i}',status='completed',conclusion='failure' if i==2 else 'success') for i in range(20)]
  g=Mock();g.call.side_effect=lambda method,path:{'jobs':jobs} if '/jobs?' in path else {'artifacts':[{'name':'catalog-result-60-google_play-2','expired':False}]}
  self.assertEqual(original_failed_slots(g,{'id':1},'google_play'),{22,42})
 def test_grouped_repair_requires_all_workers(self):
  g=Mock();jobs=[dict(name='validate',status='completed',conclusion='success'),dict(name='google_play repair worker 2',status='completed',conclusion='success')]
  g.call.return_value={'jobs':jobs};verify_repair_jobs(g,{'id':1},'google_play',[2,22,42])
  with self.assertRaises(RuntimeError):verify_repair_jobs(g,{'id':1},'google_play',[2,22,42,3])
if __name__=='__main__':unittest.main()
