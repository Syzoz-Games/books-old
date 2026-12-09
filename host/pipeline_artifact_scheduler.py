"""Host-pulled artifact delivery: collectors never connect to this machine."""
import fcntl
import gzip
import hashlib
import http.client
import json
import os
import re
from pathlib import Path
import secrets
import shutil
import subprocess
import tempfile
import time
from urllib.error import HTTPError
from urllib.parse import quote, urlparse
from urllib.request import Request, HTTPRedirectHandler, build_opener
import zipfile

from pipeline_scheduler import GitHub, GitHubRejected, DispatchOutbox, dispatch_key
from catalog_pipeline.artifact_crypto import transform
from catalog_pipeline.artifact_jobs import unpack, digest
from artifact_cleanup import cleanup_stage_artifacts, cleanup_orphan_temporaries

WORKFLOWS={p:'catalog-artifact-'+p+'.yml' for p in ('google_play','steam')}


def atomic_json(path,value):
    path=Path(path);path.parent.mkdir(parents=True,exist_ok=True,mode=0o700)
    fd,temporary=tempfile.mkstemp(dir=path.parent,prefix='.state-')
    try:
        with os.fdopen(fd,'w') as output:
            json.dump(value,output);output.flush();os.fsync(output.fileno())
        os.replace(temporary,path)
    finally:
        if os.path.exists(temporary):os.unlink(temporary)


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs):return None


class ArtifactGitHub(GitHub):
    def download(self,path,destination):
        url='https://api.github.com/repos/'+self.repository+path
        headers={'Authorization':'Bearer '+self.token,'Accept':'application/vnd.github+json','X-GitHub-Api-Version':'2022-11-28','User-Agent':'SyzozCatalogController'}
        opener=build_opener(NoRedirect())
        for redirect in range(4):
            try:
                response=opener.open(Request(url,headers=headers),timeout=60)
                break
            except HTTPError as error:
                if error.code not in (301,302,303,307,308):
                    code=error.code;error.close();raise RuntimeError('Artifact download HTTP '+str(code)) from None
                location=error.headers.get('Location','');error.close()
                parsed=urlparse(location)
                if parsed.scheme!='https' or not parsed.hostname or parsed.username or parsed.password:
                    raise RuntimeError('Unsafe artifact redirect')
                # Signed storage redirects never receive the GitHub API credential.
                url=location;headers={'User-Agent':'SyzozCatalogController'}
        else:raise RuntimeError('Too many artifact redirects')
        temporary=Path(str(destination)+'.partial')
        try:
            with response,temporary.open('wb') as output:
                total=0
                while block:=response.read(1024*1024):
                    total+=len(block)
                    if total>2*1024**3:raise RuntimeError('Artifact download exceeds limit')
                    output.write(block)
                output.flush();os.fsync(output.fileno())
            os.replace(temporary,destination)
        finally:
            if temporary.exists():temporary.unlink()

    def upload(self,release_id,path):
        path=Path(path)
        connection=http.client.HTTPSConnection('uploads.github.com',timeout=120)
        try:
            url='/repos/'+self.repository+'/releases/'+str(release_id)+'/assets?name='+quote(path.name,safe='')
            connection.putrequest('POST',url)
            for name,value in {'Authorization':'Bearer '+self.token,'User-Agent':'SyzozCatalogController',
                               'Content-Type':'application/octet-stream','Content-Length':str(path.stat().st_size)}.items():
                connection.putheader(name,value)
            connection.endheaders()
            with path.open('rb') as source:
                while block:=source.read(1024*1024):connection.send(block)
            response=connection.getresponse();body=response.read(1000000)
            if response.status!=201:raise RuntimeError('Input upload HTTP '+str(response.status))
            return json.loads(body)
        finally:connection.close()

    def artifacts(self,run):
        output=[]
        for page in range(1,20):
            batch=self.call('GET',f'/actions/runs/{run}/artifacts?per_page=100&page={page}')['artifacts']
            output.extend(batch)
            if len(batch)<100:return output
        raise RuntimeError('Unexpected artifact count')


class Controller:
    def __init__(self,root):self.root=Path(root)
    def __call__(self,request,artifact=False,timeout=55):
        filename='pipeline-artifact-controller.php' if artifact else 'pipeline-controller.php'
        result=subprocess.run(['/usr/local/bin/php',str(self.root/filename)],input=json.dumps(request).encode(),
                              stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=timeout)
        if result.returncode:
            # PHP errors contain validator names, not request payloads/tokens.
            raise RuntimeError(filename+': '+result.stderr.decode('utf8','replace')[-1200:])
        return json.loads(result.stdout)


def publish_inputs(root,cycle,provider,sha,control,github):
    directory=root/f'{cycle}-{provider}'
    directory.mkdir(mode=0o700,parents=True,exist_ok=True)
    snapshot=directory/'inputs';snapshot.mkdir(mode=0o700,exist_ok=True)
    manifest_path=directory/'input-manifest.json'
    if manifest_path.exists():manifest=json.loads(manifest_path.read_text())
    else:
        manifest=control({'action':'export','cycle':cycle,'provider':provider,'directory':str(snapshot)},artifact=True,timeout=900)
        atomic_json(manifest_path,manifest)
    encrypted=directory/'encrypted';encrypted.mkdir(mode=0o700,exist_ok=True)
    for name,expected in manifest['files'].items():
        source=snapshot/name
        if digest(source)!=expected:raise RuntimeError('Host input snapshot changed')
        stem='known' if name=='known.jsonl' else Path(name).stem
        target=encrypted/(stem+'.enc')
        if not target.exists():
            compressed=encrypted/(stem+'.gz')
            with source.open('rb') as reader,gzip.open(compressed,'wb',compresslevel=3) as writer:
                shutil.copyfileobj(reader,writer,1024*1024)
            transform(compressed,target,os.environ['STEAM_SYNC_TOKEN'],f'input/{cycle}/{provider}/{stem}')
            compressed.unlink()
    tag=f'catalog-input-{cycle}-{provider}'
    try:release=github.call('GET','/releases/tags/'+tag)
    except GitHubRejected as error:
        if error.status!=404:raise
        release=github.call('POST','/releases',{'tag_name':tag,'target_commitish':sha,'name':tag,
                           'body':'Encrypted temporary catalog assignments.','prerelease':True,'make_latest':'false'})
    # Dispatch this immutable tag, never a branch that can move after export.
    resolved=github.call('GET','/commits/'+quote(tag,safe=''))
    if resolved.get('sha')!=sha:raise RuntimeError('Input tag points to a different source revision')
    assets={item['name']:item for item in github.call('GET',f'/releases/{release["id"]}/assets?per_page=100')}
    for path in sorted(encrypted.glob('*.enc')):
        if path.name in assets:
            remote=assets[path.name]
            if remote.get('state')=='starter':
                # GitHub documents an empty starter asset after upstream 502.
                # Only this unfinished state may be replaced; completed input
                # snapshots remain immutable and mismatches fail closed.
                github.call('DELETE','/releases/assets/'+str(int(remote['id'])))
            else:
                if remote.get('state')!='uploaded' or remote['size']!=path.stat().st_size or remote.get('digest') not in (None,'sha256:'+digest(path)):
                    raise RuntimeError('Published input differs from immutable snapshot')
                continue
        github.upload(release['id'],path)
    atomic_json(directory/'release.json',{'id':release['id'],'tag':tag})
    return tag


def unpack_zip(source,destination,allowed):
    destination=Path(destination);destination.mkdir(parents=True,exist_ok=True,mode=0o700)
    with zipfile.ZipFile(source) as archive:
        total=0;seen=set()
        for item in archive.infolist():
            if item.is_dir():continue
            if item.filename not in allowed or item.filename in seen:raise RuntimeError('Unexpected GitHub artifact member')
            seen.add(item.filename);total+=item.file_size
            if total>2*1024**3:raise RuntimeError('Expanded GitHub artifact too large')
            target=destination/item.filename;target.parent.mkdir(parents=True,exist_ok=True)
            with archive.open(item) as reader,target.open('wb') as writer:shutil.copyfileobj(reader,writer,1024*1024)
        return seen


def validate_plan(plan,cycle,provider,observed):
    provenance=plan.get('github',{})
    if (plan.get('cycle')!=cycle or plan.get('provider')!=provider or plan.get('workers')!=60 or
        plan.get('delivery')!='artifact-v1' or provenance.get('run_id')!=str(observed['id']) or
        provenance.get('sha')!=observed['head_sha'] or type(provenance.get('attempt')) is not int or
        not 1<=provenance['attempt']<=observed['run_attempt']):raise RuntimeError('Wrong provider plan provenance')


def publish_directory(destination,extract,required):
    """An interrupted extraction never becomes a ready queue entry."""
    destination=Path(destination)
    with tempfile.TemporaryDirectory(dir=destination.parent,prefix='.extract-') as temporary:
        staged=Path(temporary)/'complete';staged.mkdir(mode=0o700)
        extract(staged)
        if any(not (staged/name).is_file() for name in required):
            raise RuntimeError('Artifact is missing required files')
        for path in staged.rglob('*'):
            if path.is_file():
                with path.open('rb') as stream:os.fsync(stream.fileno())
        os.replace(staged,destination)
        descriptor=os.open(destination.parent,os.O_RDONLY)
        try:os.fsync(descriptor)
        finally:os.close(descriptor)


def consume(root,cycle,provider,observed,control,github,seconds=180,repair=None):
    directory=root/f'{cycle}-{provider}';directory.mkdir(mode=0o700,parents=True,exist_ok=True)
    cleanup_orphan_temporaries(directory)
    artifacts=github.artifacts(observed['id'])
    available={a['name']:a for a in artifacts if not a.get('expired')}
    result_sources={}
    if repair:
        repaired=github.artifacts(repair['observed']['id'])
        allowed=set(repair['slots'])|({60} if provider=='steam' else set())
        for slot in allowed:
            name=f'catalog-result-{cycle}-{provider}-{slot}' if slot<60 else f'catalog-rankings-{cycle}-{provider}'
            matches=[a for a in repaired if a.get('name')==name and not a.get('expired')]
            if len(matches)>1:raise RuntimeError('Ambiguous repaired result')
            # A repaired slot may only use its authorized repair provenance.
            available.pop(name,None)
            if matches:available[name]=matches[0]
            result_sources[slot]=repair['observed']
    plan_name=f'catalog-plan-{cycle}-{provider}'
    plan_dir=directory/'plan'
    required_plan={'pipeline-plan.json'}
    if provider=='steam':required_plan.add('pipeline-rankings/plan.json')
    if not all((plan_dir/name).is_file() and not (plan_dir/name).is_symlink() for name in required_plan):
        if plan_name not in available:
            if plan_dir.exists():raise RuntimeError('Incomplete cached plan has no delivery artifact')
            return {'state':'awaiting_plan'}
        if plan_dir.exists():shutil.rmtree(plan_dir)
        with tempfile.TemporaryDirectory(dir=directory,prefix='.plan-download-') as temporary:
            archive=Path(temporary)/'plan.zip'
            github.download('/actions/artifacts/'+str(available[plan_name]['id'])+'/zip',archive)
            publish_directory(plan_dir,lambda target:unpack_zip(archive,target,{'pipeline-plan.json','pipeline-rankings/plan.json'}),
                              required_plan)
    plan=json.loads((plan_dir/'pipeline-plan.json').read_text());validate_plan(plan,cycle,provider,observed)
    plan_hash=digest(plan_dir/'pipeline-plan.json')
    if repair and repair['plan_sha256']!=plan_hash:raise RuntimeError('Repair changed original plan')
    control({'action':'plan','cycle':cycle,'provider':provider,'manifest':plan['discovery'],'plan_hash':plan_hash},artifact=True)
    receipts=[]
    for slot in range(61 if provider=='steam' else 60):
        name=f'catalog-result-{cycle}-{provider}-{slot}' if slot<60 else f'catalog-rankings-{cycle}-{provider}'
        if name in available:receipts.append({'slot':slot,'artifact_id':available[name]['id']})
    receipts.sort(key=lambda item:item['artifact_id'])
    control({'action':'receipts','cycle':cycle,'provider':provider,'artifacts':receipts,'checked_at':int(time.time())},artifact=True)
    slots=control({'action':'slots','cycle':cycle,'provider':provider},artifact=True)['slots']
    pending=[]
    for row in slots:
        slot=int(row['slot'])
        if row['state']=='done':
            # Recover a crash after the SQL commit but before cache deletion.
            leftover=directory/'queue'/str(slot)
            if leftover.exists():shutil.rmtree(leftover)
        name=f'catalog-result-{cycle}-{provider}-{slot}' if slot<60 else f'catalog-rankings-{cycle}-{provider}'
        payload=directory/'queue'/str(slot)/'payload'
        cached=all((payload/name).is_file() and not (payload/name).is_symlink()
                   for name in ('manifest.json','commands.jsonl'))
        if row['state']!='done' and (cached or payload.exists() or name in available):
            pending.append((available.get(name),row))
    # A cached payload was already admitted to the queue; finish it even if
    # GitHub has expired/deleted its delivery artifact. Provenance and checksum
    # are still validated below and by the canonical importer.
    # Finish an admitted partial import before taking another upload, even if
    # GitHub exposes an older artifact after its upload finally completes.
    # Legacy interrupted ticks may have left several partial imports: drain
    # the oldest one deterministically rather than preempting it again.
    pending.sort(key=lambda pair:(0,int(pair[1].get('updated_at') or 0),int(pair[1]['slot']))
                 if pair[1]['state']=='applying' else (1,pair[0]['id'] if pair[0] else -1,int(pair[1]['slot'])))
    active_file=directory/'active-import.json'
    if active_file.exists():
        active=json.loads(active_file.read_text()).get('slot')
        if type(active) is not int or not 0<=active<=60:raise RuntimeError('Invalid active import pointer')
        pending.sort(key=lambda pair:0 if int(pair[1]['slot'])==active else 1)
    deadline=time.monotonic()+seconds;applied=[]
    for artifact,row in pending:
        if time.monotonic()>=deadline:break
        slot=int(row['slot']);queue=directory/'queue'/str(slot);queue.mkdir(parents=True,exist_ok=True,mode=0o700)
        bundle=queue/'result.enc';payload=queue/'payload'
        if not all((payload/name).is_file() and not (payload/name).is_symlink()
                   for name in ('manifest.json','commands.jsonl')):
            if artifact is None:raise RuntimeError('Incomplete cached result has no delivery artifact')
            if payload.exists():shutil.rmtree(payload)
            archive=queue/'download.zip'
            github.download('/actions/artifacts/'+str(artifact['id'])+'/zip',archive)
            unpack_zip(archive,queue,{'result.enc'});archive.unlink()
            publish_directory(payload,lambda target:unpack(bundle,target,f'results/{cycle}/{provider}/{slot}',
                              {'manifest.json','commands.jsonl','rankings.json'}),{'manifest.json','commands.jsonl'})
        metadata=json.loads((payload/'manifest.json').read_text());g=metadata.get('github',{})
        source=result_sources.get(slot,observed)
        if (metadata.get('cycle')!=cycle or metadata.get('provider')!=provider or metadata.get('slot')!=slot or
            metadata.get('state')!='collected' or metadata.get('plan_sha256')!=plan_hash or
            g.get('run_id')!=str(source['id']) or g.get('sha')!=source['head_sha'] or
            type(g.get('attempt')) is not int or not 1<=g['attempt']<=source['run_attempt']):
            raise RuntimeError('Wrong result artifact provenance')
        input_hash=metadata.get('input_sha256') if slot<60 else plan_hash
        if input_hash!=row['input_hash']:raise RuntimeError('Result belongs to another input snapshot')
        atomic_json(active_file,{'slot':slot})
        # The PHP importer verifies the complete command-file checksum before
        # applying any mutation, including cached/replayed artifacts.
        import_seconds=max(1,min(160,int(deadline-time.monotonic())))
        result=control({'action':'import','cycle':cycle,'provider':provider,'slot':slot,'input_hash':input_hash,
                        'result_hash':metadata['sha256'],'file':str(payload/'commands.jsonl'),
                        'commands':metadata['commands'],'seconds':import_seconds},artifact=True,timeout=import_seconds+15)
        if result['state']=='done':
            # SQL is authoritative; deleting cache is safe even after a crash.
            shutil.rmtree(queue);applied.append(slot)
            active_file.unlink(missing_ok=True)
        else:break  # One FIFO importer; other artifacts remain durably on GitHub.
    finish=control({'action':'finish','cycle':cycle,'provider':provider},artifact=True)
    return {'state':'importing','newly_applied':applied,'waiting_artifacts':len(pending)-len(applied),'completion':finish}


def cleanup_retired(root,control,github):
    for directory in root.iterdir():
        match=re.fullmatch(r'([1-9][0-9]*)-(google_play|steam)',directory.name)
        if not match or not directory.is_dir():continue
        cycle,provider=int(match[1]),match[2]
        authorization=control({'action':'retired','cycle':cycle,'provider':provider},artifact=True)
        if authorization.get('retired') is not True:
            continue
        repair_path=directory/'repair.json'
        if repair_path.exists():
            repair=json.loads(repair_path.read_text())
            owners=authorization.get('runs',[])
            if (repair.get('cycle')!=cycle or repair.get('provider')!=provider or len(owners)!=1
                    or owners[0]['run_id']!=repair.get('original_run_id') or owners[0]['sha']!=repair.get('original_sha')):
                raise RuntimeError('Retired repair ownership mismatch')
            authorization={**authorization,'runs':owners+[{'run_id':repair['repair_run_id'],'sha':repair['repair_sha'],'path':repair['repair_path']}]}
        cleaned=cleanup_stage_artifacts(cycle,provider,lambda *_:authorization,github)
        if cleaned['state']!='cleaned':continue
        release_file=directory/'release.json'
        if release_file.exists():
            release=json.loads(release_file.read_text())
            if release.get('tag')!=f'catalog-input-{cycle}-{provider}':
                raise RuntimeError('Unexpected cleanup release identity')
            for path in ('/releases/'+str(int(release['id'])), '/git/refs/tags/'+release['tag']):
                try:github.call('DELETE',path)
                except GitHubRejected as error:
                    if error.status!=404:raise
        shutil.rmtree(directory)


def retry_failed(directory,observed,github,now=None):
    """Persist retry intent before POST, including when its response is lost."""
    now=time.time() if now is None else now
    state_file=Path(directory)/'retry.json'
    previous=json.loads(state_file.read_text()) if state_file.exists() else {}
    identity={'run_id':str(observed['id']),'attempt':observed['run_attempt']}
    if (all(previous.get(k)==v for k,v in identity.items()) and
            now-previous.get('requested_at',0)<120):
        return {'retry_state':'awaiting_retry_acknowledgement'}
    atomic_json(state_file,{**identity,'requested_at':now})
    try:github.call('POST',f'/actions/runs/{observed["id"]}/rerun-failed-jobs',{})
    except GitHubRejected as error:
        if error.status!=422:raise
        fresh=github.call('GET',f'/actions/runs/{observed["id"]}')
        for key in ('id','head_sha','path','event'):
            if fresh.get(key)!=observed.get(key):raise RuntimeError('Run identity changed during retry')
        if fresh.get('status')!='completed' or fresh.get('run_attempt')!=observed['run_attempt']:
            return {'retry_state':'awaiting_retry_acknowledgement'}
        # Preserve the actual rejection. Never reset assignments or silently
        # mark an unrecoverable GitHub attempt as a completed provider stage.
        raise RuntimeError('GitHub rejected failed-job retry for unchanged completed run') from error
    return {'retry_state':'retrying_failed_jobs'}


def safe_error(error):
    # urllib errors may contain signed storage URLs; never persist those.
    message=re.sub(r'https?://[^\s]+','<redacted-url>',str(error))
    return type(error).__name__+': '+message[:1200]


def step(root,control,github,ref='main'):
    state=control({'action':'status'})
    if int(state.get('paused',0)):return {'state':'paused'}
    cleanup_error=None
    try:cleanup_retired(root,control,github)
    except Exception as error:cleanup_error=safe_error(error)
    result=active_step(root,control,github,ref,state)
    if cleanup_error:result['cleanup_error']=cleanup_error
    return result


def active_step(root,control,github,ref,state):
    if state.get('active_cycle') is None:return control({'action':'start'})
    cycle=int(state['active_cycle'])
    if state['cycle']['state']=='index':return control({'action':'index','cycle':cycle})
    provider=state['provider'];workflow=WORKFLOWS[provider];run=state.get('run')
    outbox=DispatchOutbox(root/'dispatch-private.json')
    if not run:
        pending=outbox.record
        if not pending or pending.get('cycle')!=cycle or pending.get('provider')!=provider:
            pending={'cycle':cycle,'provider':provider,'sha':github.call('GET','/commits/'+quote(ref,safe=''))['sha'],
                     'ticket':secrets.token_hex(32),'attempted_at':None}
            outbox.save(pending)
        tag=publish_inputs(root,cycle,provider,pending['sha'],control,github)
        control({'action':'dispatch-ticket','cycle':cycle,'provider':provider,'sha':pending['sha'],'ticket':pending['ticket']})
        # Registration precedes dispatch. If interrupted, the unbound-run branch
        # below searches GitHub before repeating the same correlation key.
        pending.update(input_tag=tag,attempted_at=time.time());outbox.save(pending)
        github.call('POST','/actions/workflows/'+workflow+'/dispatches',{'ref':tag,'inputs':{
            'cycle':str(cycle),'dispatch_key':dispatch_key(pending['ticket']),'input_tag':tag}})
        return {'state':'dispatched','cycle':cycle,'provider':provider}
    if run['run_id'] is None:
        listing=github.call('GET','/actions/workflows/'+workflow+'/runs?event=workflow_dispatch&per_page=100')['workflow_runs']
        matches=[r for r in listing if r.get('display_title','').endswith(' · '+run['dispatch_key']) and r.get('head_sha')==run['expected_sha'] and r.get('path')=='.github/workflows/'+workflow]
        if matches:
            candidate=min(matches,key=lambda r:r['id'])
            result=control({'action':'attach-run','cycle':cycle,'provider':provider,'run_id':str(candidate['id']),'dispatch_key':run['dispatch_key']})
            if result.get('attached'):outbox.clear()
            return {'state':'attached','run_id':candidate['id']}
        pending=outbox.record
        if pending and pending.get('cycle')==cycle and pending.get('provider')==provider and dispatch_key(pending['ticket'])==run['dispatch_key'] and time.time()-(pending.get('attempted_at') or 0)>300:
            tag=pending.get('input_tag') or publish_inputs(root,cycle,provider,pending['sha'],control,github)
            pending.update(input_tag=tag,attempted_at=time.time());outbox.save(pending)
            github.call('POST','/actions/workflows/'+workflow+'/dispatches',{'ref':tag,'inputs':{'cycle':str(cycle),'dispatch_key':run['dispatch_key'],'input_tag':tag}})
        return {'state':'awaiting_dispatch'}
    observed=github.call('GET','/actions/runs/'+str(run['run_id']))
    if (str(observed.get('id'))!=run['run_id'] or observed.get('head_sha')!=run['expected_sha'] or
        observed.get('path')!='.github/workflows/'+workflow or observed.get('event')!='workflow_dispatch'):
        raise RuntimeError('GitHub run does not match authorized artifact stage')
    identity={'run_id':str(observed['id']),'sha':observed['head_sha'],'attempt':observed['run_attempt'],'dispatch_key':run['dispatch_key']}
    control({'action':'observe','cycle':cycle,'provider':provider,'observed':identity},artifact=True)
    recovery={}
    directory=root/f'{cycle}-{provider}';repair=None
    if (directory/'repair.json').exists():
        try:
            from artifact_repair_control import verified_repair
            repair=verified_repair(directory,cycle,provider,observed,github)
            recovery['repair_run_id']=str(repair['observed']['id'])
            recovery['repair_status']=repair['observed']['status']
            if repair['observed']['status']=='completed' and repair['observed']['conclusion'] in ('failure','timed_out'):
                recovery.update(retry_failed(directory/'repair-retry',repair['observed'],github))
        except Exception as error:
            # Never reinterpret cached repair payloads as original-run results
            # when GitHub is temporarily unavailable. Keep the durable cursor
            # and let the next scheduler tick verify the same repair again.
            return {'cycle':cycle,'provider':provider,'state':'awaiting_repair_verification',
                    'repair_error':safe_error(error)}
    if (observed['status']=='completed' and observed['conclusion'] in ('failure','timed_out')
            and not (directory/'repair.json').exists() and not (directory/'repair-pending.json').exists()):
        # Collection recovery and host imports are independent. A malformed or
        # temporarily unavailable artifact must not prevent failed runners from
        # restarting; a rejected retry must not prevent existing imports.
        try:recovery.update(retry_failed(root/f'{cycle}-{provider}',observed,github))
        except Exception as error:
            recovery['retry_error']=safe_error(error)
    try:delivery=consume(root,cycle,provider,observed,control,github,repair=repair)
    except Exception as error:
        delivery={'state':'import_error','import_error':safe_error(error)}
    successful=(observed['status']=='completed' and observed['conclusion']=='success')
    if repair:successful=repair['observed']['status']=='completed' and repair['observed']['conclusion']=='success'
    if successful and 'repair_error' not in recovery:
        if delivery.get('completion',{}).get('status',{}).get('ready'):
            return control({'action':'advance','cycle':cycle,'provider':provider,'observed':identity})
    return {'cycle':cycle,'provider':provider,'run_status':observed['status'],**delivery,**recovery}


def main():
    root=Path(__file__).resolve().parent
    with (root/'pipeline-controller.lock').open('a') as lock:
        try:fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
        except BlockingIOError:print('{"state":"busy"}');return
        settings_path=root/'pipeline-settings.json'
        settings=json.loads(settings_path.read_text()) if settings_path.exists() else {'repository':'Syzoz-Games/books-old','ref':'main'}
        private=json.loads((root.parent/'apkpure-catalog/play-history-control-private.json').read_text())
        sync=json.loads((root.parent/'steam-catalog/private.json').read_text())
        os.environ['STEAM_SYNC_TOKEN']=sync['upload_token']
        data=root/'artifact-delivery';data.mkdir(mode=0o700,exist_ok=True)
        print(json.dumps(step(data,Controller(root),ArtifactGitHub(private['dispatch_token'],settings['repository']),settings.get('ref','main'))),flush=True)


if __name__=='__main__':main()
