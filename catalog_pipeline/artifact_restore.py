"""Fail-closed restoration of a previous runner's encrypted checkpoint."""
import argparse
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import zipfile


def select_checkpoint(artifacts, cycle, provider, slot):
    checkpoint=f'catalog-checkpoint-{cycle}-{provider}-{slot}'
    candidates=[]
    for artifact in artifacts:
        name=artifact.get('name','')
        match=re.fullmatch(re.escape(checkpoint)+r'-attempt-([1-9][0-9]*)',name)
        if name==checkpoint or match:
            candidates.append((int(match[1]) if match else 0,artifact))
    if candidates:
        newest=max(attempt for attempt,_ in candidates)
        matches=[a for attempt,a in candidates if attempt==newest]
        if len(matches)!=1:raise RuntimeError('Ambiguous saved collection checkpoint')
        if matches[0].get('expired'):raise RuntimeError('Saved checkpoint expired; refusing to discard prior collection progress')
        return matches[0]['id']
    if any(a.get('name')==f'catalog-result-{cycle}-{provider}-{slot}' for a in artifacts):
        raise RuntimeError('Published result has no recoverable checkpoint; refusing to recollect committed work')
    return None


def list_artifacts(run=None):
    repository = os.environ['GITHUB_REPOSITORY']
    run = os.environ['GITHUB_RUN_ID'] if run is None else str(run)
    if not re.fullmatch(r'[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+', repository) or not re.fullmatch(r'[1-9][0-9]*', run):
        raise ValueError('Invalid GitHub run identity')
    endpoint = f'/repos/{repository}/actions/runs/{run}/artifacts?per_page=100'
    # A failed listing/download is not evidence that a checkpoint does not exist.
    response = subprocess.run(['gh', 'api', '--paginate', '--slurp', endpoint],
                              check=True, stdout=subprocess.PIPE, timeout=180)
    pages = json.loads(response.stdout)
    if not isinstance(pages, list) or not pages or any(not isinstance(p, dict) or not isinstance(p.get('artifacts'), list) for p in pages):
        raise ValueError('Invalid GitHub artifact listing')
    return repository, [a for page in pages for a in page['artifacts']]


def download_artifact(repository, artifact, destination, member):
    if type(artifact) is not int or artifact < 1:
        raise ValueError('Invalid checkpoint artifact identity')
    destination = Path(destination)
    with tempfile.TemporaryDirectory(dir=destination.parent) as directory:
        archive = Path(directory)/'checkpoint.zip'
        with archive.open('wb') as output:
            subprocess.run(['gh', 'api', f'/repos/{repository}/actions/artifacts/{artifact}/zip'],
                           check=True, stdout=output, timeout=600)
        with zipfile.ZipFile(archive) as incoming:
            entries = incoming.infolist()
            if len(entries) != 1 or entries[0].filename != member or entries[0].is_dir() or entries[0].file_size > 2*1024**3 + 16384:
                raise ValueError('Invalid checkpoint artifact archive')
            staged = Path(directory)/'resume.enc'
            with incoming.open(entries[0]) as reader, staged.open('wb') as output:
                shutil.copyfileobj(reader, output, 1024*1024)
                output.flush(); os.fsync(output.fileno())
        os.replace(staged, destination)
    return True


def restore(cycle, provider, slot, destination='resume.enc'):
    repository, artifacts = list_artifacts()
    if any(a.get('name')==f'catalog-result-{cycle}-{provider}-{slot}' for a in artifacts):
        print(json.dumps({'phase':'checkpoint_restore','state':'published_result_available'}),flush=True)
        return False  # work() validates/reuses that exact result; never recollects.
    artifact = select_checkpoint(artifacts, cycle, provider, slot)
    if artifact is None:
        print(json.dumps({'phase': 'checkpoint_restore', 'state': 'no_prior_checkpoint'}), flush=True)
        return False
    download_artifact(repository, artifact, destination, 'checkpoint.enc')
    print(json.dumps({'phase': 'checkpoint_restore', 'state': 'restored'}), flush=True)
    return True


def restore_completed_result(cycle,provider,slot,destination='result.enc'):
    repository,artifacts=list_artifacts()
    matches=[a for a in artifacts if a.get('name')==f'catalog-result-{cycle}-{provider}-{slot}']
    if not matches:return False
    if len(matches)!=1 or matches[0].get('expired'):
        raise RuntimeError('Published result is ambiguous or expired; refusing to recollect')
    if provider=='steam':
        parts=[a for a in artifacts if a.get('name')==f'catalog-ranking-part-{cycle}-steam-{slot}']
        if len(parts)!=1 or parts[0].get('expired'):
            raise RuntimeError('Published Steam result is missing its immutable ranking partition')
    return download_artifact(repository,matches[0]['id'],destination,'result.enc')


def restore_plan(cycle, provider, destination='.', origin=None):
    """Reuse exact published plan bytes after a prepare upload/reply failure."""
    repository, artifacts = list_artifacts(origin['run_id']) if origin else list_artifacts()
    expected=origin or {'run_id':os.environ['GITHUB_RUN_ID'],'sha':os.environ['GITHUB_SHA'],'attempt':int(os.environ['GITHUB_RUN_ATTEMPT'])}
    matches = [a for a in artifacts if a.get('name') == f'catalog-plan-{cycle}-{provider}']
    if not matches:
        return False
    if len(matches) != 1 or matches[0].get('expired'):
        raise RuntimeError('Published plan is ambiguous or expired; refusing to replace it')
    artifact=matches[0]['id']
    if type(artifact) is not int or artifact<1:raise ValueError('Invalid plan artifact identity')
    destination=Path(destination)
    required={'pipeline-plan.json'}
    if provider=='steam':required.add('pipeline-rankings/plan.json')
    with tempfile.TemporaryDirectory(dir=destination) as temporary:
        archive=Path(temporary)/'plan.zip'
        with archive.open('wb') as output:
            subprocess.run(['gh','api',f'/repos/{repository}/actions/artifacts/{artifact}/zip'],
                           check=True,stdout=output,timeout=600)
        with zipfile.ZipFile(archive) as incoming:
            entries=[entry for entry in incoming.infolist() if not entry.is_dir()]
            if (len(entries)!=len(required) or {entry.filename for entry in entries}!=required or
                    sum(entry.file_size for entry in entries)>32*1024*1024):
                raise ValueError('Invalid published plan archive')
            data={entry.filename:incoming.read(entry) for entry in entries}
        plan=json.loads(data['pipeline-plan.json']);g=plan.get('github',{})
        if (plan.get('cycle')!=cycle or plan.get('provider')!=provider or plan.get('workers')!=60 or
                plan.get('delivery')!='artifact-v1' or g.get('run_id')!=expected['run_id'] or
                g.get('sha')!=expected['sha'] or type(g.get('attempt')) is not int or
                not 1<=g['attempt']<=expected['attempt']):
            raise ValueError('Published plan provenance mismatch')
        # Validate every member before replacing anything. Preserve original
        # bytes: the host and checkpoints bind to their exact SHA256.
        if provider=='steam' and not isinstance(json.loads(data['pipeline-rankings/plan.json']),dict):
            raise ValueError('Invalid published ranking plan')
        for name,content in data.items():
            target=destination/name;target.parent.mkdir(parents=True,exist_ok=True)
            staged=Path(temporary)/Path(name).name
            with staged.open('wb') as output:
                output.write(content);output.flush();os.fsync(output.fileno())
            os.replace(staged,target)
    return True


def restore_ranking_result(cycle, destination='result.enc'):
    repository, artifacts = list_artifacts()
    matches = [a for a in artifacts if a.get('name') == f'catalog-rankings-{cycle}-steam']
    if not matches:
        return False
    if len(matches) != 1 or matches[0].get('expired'):
        raise RuntimeError('Published ranking result is ambiguous or expired; refusing to replace it')
    return download_artifact(repository, matches[0]['id'], destination, 'result.enc')


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--cycle', type=int, required=True)
    parser.add_argument('--provider', choices=['google_play', 'steam'], required=True)
    parser.add_argument('--slot', type=int, required=True)
    args = parser.parse_args()
    if args.cycle < 1 or not 0 <= args.slot < 60:
        parser.error('Invalid cycle or slot')
    restore(args.cycle, args.provider, args.slot)


if __name__ == '__main__':
    main()
