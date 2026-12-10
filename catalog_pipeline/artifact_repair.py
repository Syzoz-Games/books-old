"""Explicit corrected-code resume of an immutable origin run's assignments.

The repair's GITHUB_* identity is never changed. Only plan validation uses the
verified origin; output manifests retain the actual executing repair run.
"""
import argparse
import json
import os
from pathlib import Path
import re
import subprocess

from .artifact_restore import list_artifacts, restore_plan, select_checkpoint, download_artifact


def read_origin(cycle,provider):
    path=Path(os.environ['CATALOG_REPAIR_ORIGIN_FILE'])
    record=json.loads(path.read_text());g=record.get('github',{})
    if (record.get('cycle')!=cycle or record.get('provider')!=provider or
            not re.fullmatch(r'[1-9][0-9]*',str(g.get('run_id',''))) or
            not re.fullmatch(r'[a-f0-9]{40}',str(g.get('sha',''))) or
            type(g.get('attempt')) is not int or g['attempt']<1):
        raise ValueError('Invalid repair origin')
    return record


def setup(cycle,provider,origin_run,origin_sha,slot=None):
    if cycle<1 or provider not in ('google_play','steam') or not re.fullmatch(r'[1-9][0-9]*',origin_run) or not re.fullmatch(r'[a-f0-9]{40}',origin_sha):
        raise ValueError('Invalid repair request')
    repository=os.environ['GITHUB_REPOSITORY']
    if not re.fullmatch(r'[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+',repository):raise ValueError('Invalid repository')
    response=subprocess.run(['gh','api',f'/repos/{repository}/actions/runs/{origin_run}'],check=True,stdout=subprocess.PIPE,timeout=180)
    run=json.loads(response.stdout)
    if (str(run.get('id'))!=origin_run or run.get('head_sha')!=origin_sha or run.get('event')!='workflow_dispatch' or
            run.get('path')!=f'.github/workflows/catalog-artifact-{provider}.yml' or
            run.get('status')!='completed' or run.get('conclusion') not in ('failure','timed_out','cancelled') or
            type(run.get('run_attempt')) is not int or run['run_attempt']<1):
        raise ValueError('Repair origin is not the expected failed catalog run')
    origin={'run_id':origin_run,'sha':origin_sha,'attempt':run['run_attempt']}
    if not restore_plan(cycle,provider,origin=origin):raise RuntimeError('Repair origin plan is missing')
    record={'cycle':cycle,'provider':provider,'github':origin}
    path=Path('repair-origin.json');path.write_text(json.dumps(record))
    with open(os.environ['GITHUB_ENV'],'a') as env:env.write('CATALOG_REPAIR_ORIGIN_FILE='+str(path.resolve())+'\n')
    if slot is None:return
    if not 0<=slot<60:raise ValueError('Invalid repair slot')
    # A repeated repair attempt first resumes its own newest journal/result.
    if int(os.environ.get('GITHUB_RUN_ATTEMPT','1'))>1:
        from .artifact_restore import restore
        _,own=list_artifacts()
        names=[a.get('name','') for a in own]
        if any(name==f'catalog-result-{cycle}-{provider}-{slot}' or name.startswith(f'catalog-checkpoint-{cycle}-{provider}-{slot}-attempt-') for name in names):
            restore(cycle,provider,slot);return
    previous=os.environ.get('REPAIR_CHECKPOINT_RUN','')
    if previous:
        if not re.fullmatch(r'[1-9][0-9]*',previous) or previous in (origin_run,os.environ.get('GITHUB_RUN_ID')):
            raise ValueError('Invalid previous repair checkpoint run')
        response=subprocess.run(['gh','api',f'/repos/{repository}/actions/runs/{previous}'],check=True,stdout=subprocess.PIPE,timeout=180)
        prior=json.loads(response.stdout)
        if (str(prior.get('id'))!=previous or prior.get('event')!='workflow_dispatch' or
                prior.get('path')!='.github/workflows/catalog-artifact-repair.yml' or prior.get('status')!='completed' or
                prior.get('display_title')!=f'Catalog repair · cycle {cycle} · {provider} · origin {origin_run}'):
            raise ValueError('Previous checkpoint run does not match this repair')
        repo,artifacts=list_artifacts(previous)
        checkpoint=select_checkpoint(artifacts,cycle,provider,slot)
        if checkpoint is not None:
            download_artifact(repo,checkpoint,'resume.enc','checkpoint.enc')
            print(json.dumps({'phase':'repair_resume','origin_run':origin_run,'checkpoint_run':previous,'slot':slot,'checkpoint':True}),flush=True)
            return
    repo,artifacts=list_artifacts(origin_run)
    if any(a.get('name')==f'catalog-result-{cycle}-{provider}-{slot}' for a in artifacts):
        raise RuntimeError('Origin already published this slot; do not recollect it')
    checkpoint=select_checkpoint(artifacts,cycle,provider,slot)
    if checkpoint is not None:download_artifact(repo,checkpoint,'resume.enc','checkpoint.enc')
    print(json.dumps({'phase':'repair_resume','origin_run':origin_run,'slot':slot,'checkpoint':checkpoint is not None}),flush=True)


def ranking_parts(cycle,slots):
    origin=read_origin(cycle,'steam')['github']
    repo,old=list_artifacts(origin['run_id']);_,new=list_artifacts()
    for slot in range(60):
        source=new if slot in slots else old
        matches=[a for a in source if a.get('name')==f'catalog-ranking-part-{cycle}-steam-{slot}']
        if len(matches)!=1 or matches[0].get('expired'):
            raise RuntimeError('Missing immutable ranking partition '+str(slot))
        target=Path('results')/str(slot)/'ranking.enc';target.parent.mkdir(parents=True,exist_ok=True)
        download_artifact(repo,matches[0]['id'],target,'ranking.enc')


def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('--cycle',type=int,required=True)
    parser.add_argument('--provider',choices=['google_play','steam'],required=True)
    parser.add_argument('--origin-run',required=True)
    parser.add_argument('--origin-sha',required=True)
    parser.add_argument('--slot',type=int)
    parser.add_argument('--ranking-slots')
    args=parser.parse_args()
    if args.ranking_slots is not None:
        if args.provider!='steam':raise ValueError('Ranking repair requires Steam')
        ranking_parts(args.cycle,json.loads(args.ranking_slots))
    else:setup(args.cycle,args.provider,args.origin_run,args.origin_sha,args.slot)


if __name__=='__main__':main()
