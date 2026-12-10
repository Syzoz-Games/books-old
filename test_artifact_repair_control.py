import hashlib
import json
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import Mock

sys.path.insert(0,str(Path(__file__).parent/'host'))
from artifact_repair_control import verified_repair


class RepairControlTests(unittest.TestCase):
    def fixture(self,directory):
        plan=Path(directory)/'plan';plan.mkdir();(plan/'pipeline-plan.json').write_bytes(b'original plan')
        mapping={'cycle':56,'provider':'google_play','original_run_id':'123','original_sha':'a'*40,
                 'repair_run_id':'456','repair_sha':'b'*40,'repair_path':'.github/workflows/catalog-artifact-repair.yml',
                 'slots':[19,34,52],'plan_sha256':hashlib.sha256(b'original plan').hexdigest()}
        (Path(directory)/'repair.json').write_text(json.dumps(mapping))
        original={'id':123,'head_sha':'a'*40,'path':'.github/workflows/catalog-artifact-google_play.yml',
                  'event':'workflow_dispatch','status':'completed','conclusion':'failure','run_attempt':5}
        repair={'id':456,'head_sha':'b'*40,'path':mapping['repair_path'],'event':'workflow_dispatch',
                'display_title':'Catalog repair · cycle 56 · google_play · origin 123',
                'status':'completed','conclusion':'success','run_attempt':1}
        old=[{'name':'prepare','status':'completed','conclusion':'success'}]+[
            {'name':f'google_play collector {slot}','status':'completed','conclusion':'failure' if slot in mapping['slots'] else 'success'} for slot in range(60)]
        new=[{'name':'validate','status':'completed','conclusion':'success'}]+[
            {'name':f'google_play repair collector {slot}','status':'completed','conclusion':'success'} for slot in mapping['slots']]
        def call(method,path):
            self.assertEqual(method,'GET')
            if path=='/actions/runs/456':return repair
            self.assertIn('filter=latest',path)
            return {'jobs':old if '/123/' in path else new}
        github=Mock();github.call.side_effect=call
        return mapping,original,repair,old,new,github

    def test_exact_failed_slots_and_successful_repair_are_verified(self):
        with tempfile.TemporaryDirectory() as directory:
            mapping,old,repair,_,_,github=self.fixture(directory)
            result=verified_repair(directory,56,'google_play',old,github)
            self.assertEqual(result['slots'],[19,34,52]);self.assertEqual(result['observed'],repair)

    def test_cancelled_origin_keeps_exact_slot_validation(self):
        with tempfile.TemporaryDirectory() as directory:
            mapping,original,repair,jobs,_,github=self.fixture(directory)
            original['conclusion']='cancelled'
            for job in jobs:
                if job['conclusion']=='failure':job['conclusion']='cancelled'
            self.assertEqual(verified_repair(directory,56,'google_play',original,github)['slots'],mapping['slots'])

    def test_uncovered_original_failure_rejects_even_green_repair(self):
        with tempfile.TemporaryDirectory() as directory:
            _,original,_,jobs,_,github=self.fixture(directory);jobs[1]['conclusion']='failure'
            with self.assertRaisesRegex(RuntimeError,'exactly cover'):
                verified_repair(directory,56,'google_play',original,github)

    def test_missing_repair_job_cannot_advance(self):
        with tempfile.TemporaryDirectory() as directory:
            _,original,_,_,jobs,github=self.fixture(directory);jobs.pop()
            with self.assertRaisesRegex(RuntimeError,'omitted'):
                verified_repair(directory,56,'google_play',original,github)

    def test_wrong_repair_sha_path_and_run_reject(self):
        for key,value in [('head_sha','c'*40),('path','.github/workflows/other.yml'),('id',789)]:
            with self.subTest(key=key),tempfile.TemporaryDirectory() as directory:
                _,original,repair,_,_,github=self.fixture(directory);repair[key]=value
                with self.assertRaisesRegex(RuntimeError,'explicit authorization'):
                    verified_repair(directory,56,'google_play',original,github)

    def test_changed_plan_rejects(self):
        with tempfile.TemporaryDirectory() as directory:
            _,original,_,_,_,github=self.fixture(directory)
            (Path(directory)/'plan'/'pipeline-plan.json').write_text('different plan')
            with self.assertRaisesRegex(RuntimeError,'changed original plan'):
                verified_repair(directory,56,'google_play',original,github)

    def test_in_progress_repair_can_deliver_but_is_not_declared_success(self):
        with tempfile.TemporaryDirectory() as directory:
            _,original,repair,_,_,github=self.fixture(directory)
            repair.update(status='in_progress',conclusion=None)
            result=verified_repair(directory,56,'google_play',original,github)
            self.assertEqual(result['observed']['status'],'in_progress')
            self.assertFalse(any('/456/jobs?' in call.args[1] for call in github.call.call_args_list))


if __name__=='__main__':unittest.main()
