"""Verify an explicitly authorized corrected-code repair; never infer one.

verified_repair(directory, cycle, provider, original_observed, github) reads
directory/repair.json and returns {**mapping, 'observed': repair_run}. The caller
must still require canonical all-slot completion before advancing the stage.
"""
import hashlib
import json
from pathlib import Path
import re


def run_jobs(github, run):
    jobs=[]
    for page in range(1,21):
        response=github.call('GET',f'/actions/runs/{run["id"]}/jobs?filter=latest&per_page=100&page={page}')
        batch=response.get('jobs')
        if not isinstance(batch,list):raise RuntimeError('Invalid repair job listing')
        jobs.extend(batch)
        if len(batch)<100:return jobs
    raise RuntimeError('Repair job listing exceeds expected size')


def original_failed_slots(github, original, provider, cycle=None):
    collectors={};other=[]
    jobs=run_jobs(github,original)
    for job in jobs:
        match=re.fullmatch(re.escape(provider)+r' collector ([0-9]|[1-5][0-9])',str(job.get('name','')))
        grouped=re.fullmatch(re.escape(provider)+r' worker ([0-9]|1[0-9])',str(job.get('name','')))
        if job.get('status')!='completed':raise RuntimeError('Origin still has unfinished jobs')
        if match or grouped:
            assigned=[int(match[1])] if match else [int(grouped[1])+offset for offset in (0,20,40)]
            for slot in assigned:
                if slot in collectors:raise RuntimeError('Duplicate original collector job')
                collectors[slot]=job.get('conclusion')
        else:other.append(job)
    if set(collectors)!=set(range(60)):raise RuntimeError('Origin collector coverage is incomplete')
    for job in other:
        if provider=='steam' and job.get('name')=='rankings' and job.get('conclusion')=='skipped':continue
        if job.get('conclusion')!='success':raise RuntimeError('Origin failure is outside repair collector scope')
    if not any(job.get('name')=='prepare' and job.get('conclusion')=='success' for job in other):
        raise RuntimeError('Origin prepare did not complete')
    failed={slot for slot,conclusion in collectors.items() if conclusion in ('failure','timed_out','cancelled')}
    if any(conclusion not in ('success','failure','timed_out','cancelled') for conclusion in collectors.values()):
        raise RuntimeError('Origin collector has an unsupported outcome')
    if any(' worker ' in str(j.get('name','')) for j in jobs):
        published=set()
        for page in range(1,21):
            artifacts=github.call('GET',f'/actions/runs/{original["id"]}/artifacts?per_page=100&page={page}').get('artifacts',[])
            for artifact in artifacts:
                match=re.fullmatch(r'catalog-result-'+(str(cycle) if cycle is not None else r'[1-9][0-9]*')+'-'+re.escape(provider)+r'-([0-9]|[1-5][0-9])',artifact.get('name',''))
                if match and not artifact.get('expired'):published.add(int(match[1]))
            if len(artifacts)<100:break
        failed-=published
    return failed


def verify_repair_jobs(github, run, provider, slots):
    """A green unrelated or incomplete repair cannot authorize advancement."""
    collectors=set();validate=False;rankings=False
    for job in run_jobs(github,run):
        if job.get('status')!='completed':raise RuntimeError('Successful repair still has unfinished jobs')
        name=job.get('name','');conclusion=job.get('conclusion')
        match=re.fullmatch(re.escape(provider)+r' repair collector ([0-9]|[1-5][0-9])',str(name))
        grouped=re.fullmatch(re.escape(provider)+r' repair worker ([0-9]|1[0-9])',str(name))
        if grouped:
            assigned={s for s in slots if s%20==int(grouped[1])}
            if not assigned or collectors & assigned or conclusion!='success':raise RuntimeError('Repair worker coverage does not match authorization')
            collectors.update(assigned)
        elif match:
            slot=int(match[1])
            if slot in collectors or slot not in slots or conclusion!='success':
                raise RuntimeError('Repair collector coverage does not match authorization')
            collectors.add(slot)
        elif name=='validate' and conclusion=='success':validate=True
        elif name=='rankings' and provider=='steam' and conclusion=='success':rankings=True
        elif name=='rankings' and provider=='google_play' and conclusion=='skipped':continue
        else:raise RuntimeError('Unexpected repair job or failed completion')
    if collectors!=set(slots) or not validate or (provider=='steam' and not rankings):
        raise RuntimeError('Successful repair omitted authorized work')


def verified_repair(directory,cycle,provider,original,github):
    directory=Path(directory)
    mapping=json.loads((directory/'repair.json').read_text())
    if not isinstance(mapping,dict) or mapping.get('cycle')!=cycle or mapping.get('provider')!=provider:
        raise RuntimeError('Repair mapping belongs to another stage')
    for key in ('original_run_id','repair_run_id'):
        if not isinstance(mapping.get(key),str) or not re.fullmatch(r'[1-9][0-9]*',mapping[key]):raise RuntimeError('Invalid repair run identity')
    for key in ('original_sha','repair_sha'):
        if not isinstance(mapping.get(key),str) or not re.fullmatch(r'[a-f0-9]{40}',mapping[key]):raise RuntimeError('Invalid repair source revision')
    if not isinstance(mapping.get('plan_sha256'),str) or not re.fullmatch(r'[a-f0-9]{64}',mapping['plan_sha256']):
        raise RuntimeError('Invalid original plan checksum')
    slots=mapping.get('slots')
    if (not isinstance(slots,list) or not slots or len(slots)>60 or
            any(type(slot) is not int or not 0<=slot<60 for slot in slots) or len(set(slots))!=len(slots)):
        raise RuntimeError('Invalid authorized repair slots')
    if (provider not in ('google_play','steam') or str(original.get('id'))!=mapping['original_run_id'] or
            original.get('head_sha')!=mapping['original_sha'] or original.get('event')!='workflow_dispatch' or
            original.get('path')!=f'.github/workflows/catalog-artifact-{provider}.yml' or
            original.get('status')!='completed' or original.get('conclusion') not in ('failure','timed_out','cancelled') or
            type(original.get('run_attempt')) is not int or original['run_attempt']<1):
        raise RuntimeError('Repair origin does not match registered failed run')
    expected_path='.github/workflows/catalog-artifact-repair.yml'
    if mapping.get('repair_path')!=expected_path or mapping['repair_run_id']==mapping['original_run_id']:
        raise RuntimeError('Invalid repair workflow authorization')
    plan=directory/'plan'/'pipeline-plan.json'
    if plan.is_file() and hashlib.sha256(plan.read_bytes()).hexdigest()!=mapping['plan_sha256']:
        raise RuntimeError('Repair mapping changed original plan')
    observed=github.call('GET','/actions/runs/'+mapping['repair_run_id'])
    title=f'Catalog repair · cycle {cycle} · {provider} · origin {mapping["original_run_id"]}'
    if (str(observed.get('id'))!=mapping['repair_run_id'] or observed.get('head_sha')!=mapping['repair_sha'] or
            observed.get('path')!=expected_path or observed.get('event')!='workflow_dispatch' or
            observed.get('display_title')!=title or type(observed.get('run_attempt')) is not int or observed['run_attempt']<1):
        raise RuntimeError('Repair run does not match explicit authorization')
    if original_failed_slots(github,original,provider,cycle)!=set(slots):
        raise RuntimeError('Authorized slots do not exactly cover original failed collectors')
    if observed.get('status')=='completed' and observed.get('conclusion')=='success':
        verify_repair_jobs(github,observed,provider,slots)
    return {**mapping,'observed':observed}
