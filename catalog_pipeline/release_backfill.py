"""Independent AppStoreSpy-only release dates. No Play refresh or catalog writes."""
import argparse
import json
import math
import os
from pathlib import Path
import random
import time

from . import appstorespy, checkpoint_transport
from .worker import Worker, BudgetExhausted, CheckpointWait, CheckpointUnavailable

URL = 'https://syzoz.com/chart/release-date-checkpoint.php'


def rpc(payload, timeout):
    return checkpoint_transport.request(payload, os.environ['STEAM_SYNC_TOKEN'], timeout, url=URL)


def request_until_ack(worker, payload, deadline):
    """Keep retrying the exact submission through temporary host outages."""
    while worker.clock() < deadline-1:
        try:return worker.request(payload, min(deadline,worker.clock()+300))
        except (CheckpointWait,CheckpointUnavailable):
            print(json.dumps({'phase':'release_checkpoint_retry','action':payload['action']}),flush=True)
    raise BudgetExhausted('Release checkpoint saved for recovery')


def run_worker(run, slot, seconds, *, call=rpc, fetch=appstorespy.fetch_releases,
               clock=time.monotonic, sleep=time.sleep, cooldown=appstorespy.retry_delay,
               batch_size=50, journal=None):
    if run < 1 or not 0 <= slot < 60 or not 1 <= seconds <= 21000:
        raise ValueError('Invalid release worker configuration')
    if not 1 <= batch_size <= 50:raise ValueError('Invalid release batch size')
    deadline=clock()+seconds
    worker=Worker(run,call,clock=clock,sleep=sleep)
    counts={'found':0,'missing':0,'retry':0}
    while clock()<deadline-90:
        delay=cooldown()
        if delay>0:
            sleep(min(delay,30,max(0,deadline-clock()-90)))
            continue
        claim=request_until_ack(worker,{'action':'claim','run':run,'slot':slot,'batch_size':batch_size},deadline-30)
        state=claim.get('state')
        if state=='done':return {'state':'completed','run':run,'slot':slot,'counts':counts}
        if state=='waiting':
            sleep(min(30,max(1,claim.get('wait_seconds',30))))
            continue
        if state!='leased' or not isinstance(claim.get('packages'),list) or not 1<=len(claim['packages'])<=batch_size:
            raise ValueError('Invalid release claim')
        packages=claim['packages']
        result=fetch(packages,deadline=time.monotonic()+min(60,max(0,deadline-clock()-30)),priority=True)
        outcomes=getattr(result,'outcomes',None)
        if not isinstance(outcomes,dict) or set(outcomes)!=set(packages):
            raise ValueError('Incomplete release outcomes')
        request={'action':'submit','run':run,'slot':slot,'lease_token':claim['lease_token'],
                 'results':outcomes,'retry_after':min(86400,max(15,math.ceil(cooldown())))}
        if journal:
            temporary=journal.with_suffix('.tmp');temporary.write_text(json.dumps(request));temporary.replace(journal)
        receipt=request_until_ack(worker,request,deadline-15)
        if journal:journal.unlink(missing_ok=True)
        if receipt.get('state')=='superseded':continue
        if receipt.get('state')!='committed':raise ValueError('Release results not committed')
        for outcome in outcomes.values():counts[outcome['state']]+=1
        print(json.dumps({'phase':'release_backfill','run':run,'slot':slot,'counts':counts}),flush=True)
    return {'state':'checkpointed','run':run,'slot':slot,'counts':counts}


def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('action',choices=('prepare','work','finish'))
    parser.add_argument('--run',type=int,default=0)
    parser.add_argument('--slot',type=int,default=0)
    parser.add_argument('--seconds',type=int,default=21000)
    parser.add_argument('--new-run',action='store_true')
    args=parser.parse_args()
    if args.action=='work':
        time.sleep(random.uniform(0,4))
        print(json.dumps({'phase':'release_configuration','parallel_requests':appstorespy.CONCURRENCY,'batch_size':50,'backoff_min':appstorespy.BACKOFF_MIN,'backoff_max':appstorespy.BACKOFF_MAX}),flush=True)
        try:result=run_worker(args.run,args.slot,args.seconds,journal=Path('release-pending.json'))
        except BudgetExhausted:
            result={'state':'checkpointed','run':args.run,'slot':args.slot,'reason':'request_budget','progress_saved':True}
        Path('release-progress.json').write_text(json.dumps(result))
    else:
        request={'action':args.action,'run':args.run}
        if args.action=='prepare':request={'action':'prepare','new_run':args.new_run}
        result=Worker(max(1,args.run),rpc).request(request,time.monotonic()+900)
        if args.action=='prepare':
            with open(os.environ['GITHUB_OUTPUT'],'a') as f:f.write('run='+str(result['run'])+'\n')
        else:
            Path('release-progress.json').write_text(json.dumps(result))
            if os.environ.get('GITHUB_OUTPUT'):
                with open(os.environ['GITHUB_OUTPUT'],'a') as f:f.write('pending='+str(result['pending'])+'\n')
            if os.environ.get('GITHUB_STEP_SUMMARY'):
                with open(os.environ['GITHUB_STEP_SUMMARY'],'a') as f:
                    f.write('Release-date backfill: **'+result['state']+'**.\n\n')
                    f.write('```json\n'+json.dumps(result,indent=2)+'\n```\n')
                    if result['pending']:f.write('\nPending checks are retained for automatic continuation; successful dates are not fetched again.\n')
    print(json.dumps(result),flush=True)


if __name__=='__main__':main()
