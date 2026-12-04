"""Read-only GitHub exercise of the production concurrent provider fetch path."""
import json
import os
from pathlib import Path
import threading
import time
from .parallel import run_lanes
from play_discovery import manifest, sitemap, sitemap_url


def prepare():
    count=int(os.environ.get('PROBE_PARALLELISM','50'))
    if count not in (50,100):raise ValueError('Expected 50 or 100 probe lanes')
    tag,pages=manifest()
    Path('parallel-probe-plan.json').write_text(json.dumps({'snapshot':tag,'pages':pages,'parallelism':count,'start_at':time.time()+180}))


def probe():
    plan=json.loads(Path('parallel-probe-plan.json').read_text())
    slot=int(os.environ['WORKER_SLOT'])
    count=plan['parallelism']
    barrier=threading.Barrier(count)
    lock=threading.Lock();observations=[];started=time.time()
    def lane(number,host_rpc,fetch,deadline):
        page=slot+60*number
        try:
            packages,_=sitemap(sitemap_url(plan['snapshot'],page,plan['pages']),deadline=deadline-60)
        except Exception:
            barrier.abort();raise
        barrier.wait(timeout=120)
        delay=plan['start_at']-time.time()
        if delay>0:time.sleep(delay)
        calls=games=excluded=0;first=time.time()
        for offset in range(0,len(packages),50):
            chunk=packages[offset:offset+50]
            try:
                records,errors=fetch(chunk,timeout=30,discovery=True)
            except Exception as error:
                print(json.dumps({'phase':'probe_request_error','page':page,'error_class':type(error).__name__,'http_status':getattr(error,'code',None),'message':str(error)[:300]}),flush=True)
                raise
            calls+=1;games+=sum('play' in row for row in records.values());excluded+=sum('play' not in row for row in records.values())
            if errors:raise RuntimeError('Unresolved provider observations: '+json.dumps(errors)[:1000])
        with lock:observations.append({'page':page,'ids':len(packages),'calls':calls,'games':games,'excluded':excluded,'started_at':first,'finished_at':time.time()})
        return {'discovery_pages':0,'phases':[]}
    report={'slot':slot,'configured_lanes':count,'started_at':started}
    try:
        report.update(run_lanes(count,lambda *args: (_ for _ in ()).throw(AssertionError('Read-only probe must not contact host')),lane,540))
    except Exception as error:
        report.update(state='failed',error=type(error).__name__+': '+str(error)[:4000])
    finally:
        report.update(finished_at=time.time(),pages=observations)
        Path('parallel-probe-'+str(slot)+'.json').write_text(json.dumps(report))
        print(json.dumps(report),flush=True)
    if report['state']!='complete':raise RuntimeError('Parallel probe failed; see retained job log')


def summarize():
    reports=[json.loads(p.read_text()) for p in Path('probe-results').glob('parallel-probe-*.json')]
    result={'jobs':len(reports),'failed_slots':[r['slot'] for r in reports if r['state']!='complete'],
            'peaks':{r['slot']:r.get('peak_fetches') for r in reports},
            'fetch_spans_seconds':{r['slot']:round(max(p['finished_at'] for p in r['pages'])-min(p['started_at'] for p in r['pages']),3) for r in reports if r['pages']},
            'ids':sum(p['ids'] for r in reports for p in r['pages']),
            'fetch_calls':sum(p['calls'] for r in reports for p in r['pages']),
            'valid_games':sum(p['games'] for r in reports for p in r['pages']),
            'excluded':sum(p['excluded'] for r in reports for p in r['pages'])}
    print(json.dumps(result),flush=True)
    with open(os.environ['GITHUB_STEP_SUMMARY'],'a') as f:f.write('```json\n'+json.dumps(result,indent=2)+'\n```\n')
    if len(reports)!=60 or {r['slot'] for r in reports}!=set(range(60)) or result['failed_slots']:raise RuntimeError('Not all 60 parallel jobs completed successfully')


if __name__=='__main__':
    import sys
    {'prepare':prepare,'probe':probe,'summarize':summarize}[sys.argv[1]]()
