"""FIFO regression: newly visible deliveries cannot preempt an active import."""
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import Mock

sys.path.insert(0,str(Path(__file__).parent/'host'))
import pipeline_artifact_scheduler as scheduler


class ArtifactFIFOTests(unittest.TestCase):
    def test_repair_payload_uses_repair_identity_and_original_plan(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory)
            rows=[{'slot':19,'state':'pending','input_hash':'b'*64,'updated_at':100}]
            observed,control,imported=self.fixture(root,rows)
            stage=root/'56-google_play'
            manifest=stage/'queue/19/payload/manifest.json'
            metadata=json.loads(manifest.read_text())
            metadata['github']={'run_id':'456','sha':'c'*40,'attempt':1}
            manifest.write_text(json.dumps(metadata))
            repair={'observed':{'id':456,'head_sha':'c'*40,'run_attempt':1},'slots':[19],
                    'plan_sha256':scheduler.digest(stage/'plan/pipeline-plan.json')}
            github=Mock();github.artifacts.return_value=[]
            scheduler.consume(root,56,'google_play',observed,control,github,repair=repair)
            self.assertEqual(imported,[19])
            repair['observed']['head_sha']='d'*40
            with self.assertRaisesRegex(RuntimeError,'provenance'):
                scheduler.consume(root,56,'google_play',observed,control,github,repair=repair)
            self.assertEqual(imported,[19])

    def fixture(self,root,rows):
        stage=root/'56-google_play';plan_dir=stage/'plan';plan_dir.mkdir(parents=True)
        github_identity={'run_id':'123','sha':'a'*40,'attempt':1}
        plan={'cycle':56,'provider':'google_play','workers':60,'delivery':'artifact-v1',
              'github':github_identity,'discovery':{'pages':0}}
        (plan_dir/'pipeline-plan.json').write_text(json.dumps(plan))
        for row in rows:
            payload=stage/'queue'/str(row['slot'])/'payload';payload.mkdir(parents=True)
            (payload/'commands.jsonl').write_text('')
            (payload/'manifest.json').write_text(json.dumps({
                'cycle':56,'provider':'google_play','slot':row['slot'],'state':'collected',
                'plan_sha256':scheduler.digest(plan_dir/'pipeline-plan.json'),
                'input_sha256':'b'*64,'sha256':scheduler.digest(payload/'commands.jsonl'),
                'commands':0,'github':github_identity}))
        imported=[]
        def controller(request,**kwargs):
            if request['action']=='slots':return {'slots':rows}
            if request['action']=='import':
                imported.append(request['slot'])
                return {'state':'applying','applied_seq':1}
            return {'state':'pending'}
        return {'id':123,'head_sha':'a'*40,'run_attempt':1},Mock(side_effect=controller),imported

    def test_late_visible_older_artifact_cannot_preempt_applying_slot(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory)
            rows=[{'slot':0,'state':'pending','input_hash':'b'*64,'updated_at':200},
                  {'slot':1,'state':'applying','input_hash':'b'*64,'updated_at':100}]
            observed,control,imported=self.fixture(root,rows)
            github=Mock();github.artifacts.return_value=[
                {'id':100,'name':'catalog-result-56-google_play-0','expired':False},
                {'id':200,'name':'catalog-result-56-google_play-1','expired':False}]
            scheduler.consume(root,56,'google_play',observed,control,github)
            self.assertEqual(imported,[1])
            github.download.assert_not_called()

    def test_legacy_multiple_applying_slots_finish_oldest_first(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory)
            rows=[{'slot':0,'state':'applying','input_hash':'b'*64,'updated_at':200},
                  {'slot':1,'state':'applying','input_hash':'b'*64,'updated_at':100}]
            observed,control,imported=self.fixture(root,rows)
            github=Mock();github.artifacts.return_value=[]
            scheduler.consume(root,56,'google_play',observed,control,github)
            self.assertEqual(imported,[1])
            rows[1]['updated_at']=300
            scheduler.consume(root,56,'google_play',observed,control,github)
            self.assertEqual(imported,[1,1])
            github.download.assert_not_called()


if __name__=='__main__':unittest.main()
