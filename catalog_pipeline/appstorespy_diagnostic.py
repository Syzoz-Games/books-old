"""Read-only GitHub diagnostic of actual failed identities; no host credentials."""
import argparse
from collections import Counter
import json
from pathlib import Path
import time
from .appstorespy import fetch_releases, CONCURRENCY, URL, MAX_BODY
from urllib.request import Request, urlopen


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--sample', required=True)
    parser.add_argument('--slot', type=int, default=0)
    parser.add_argument('--workers', type=int, default=1)
    args = parser.parse_args()
    if args.workers not in (1, 60) or not 0 <= args.slot < args.workers:
        raise ValueError('Invalid diagnostic partition')
    sample = json.loads(Path(args.sample).read_text())
    packages = sample['packages'][args.slot::args.workers]
    if not packages or len(packages)>30:
        raise ValueError('Diagnostic partition must contain 1–30 identities')
    results = {}
    started=time.monotonic()
    for i in range(0,len(packages),10):
        result = fetch_releases(packages[i:i+10],deadline=time.monotonic()+60,priority=True)
        results.update(result.outcomes)
    output={'slot':args.slot,'concurrency':CONCURRENCY,'seconds':round(time.monotonic()-started,3),
            'counts':dict(Counter(r['state']+':'+r['reason'] for r in results.values())),
            'results':results,'host_writes':False}
    # Inspect only public response structure, never page bodies/session data.
    invalid = [p for p,r in results.items() if r['reason']=='invalid_response']
    if invalid:
        shapes=[]
        package=invalid[0]
        try:
            req=Request(URL,data=json.dumps({'id':[package],'gl':'US'}).encode(),
                        headers={'Content-Type':'application/json','Accept':'application/json'},method='POST')
            with urlopen(req,timeout=10) as response:
                payload=json.loads(response.read(MAX_BODY+1))
                shapes.append({'package':package,'http_status':response.status,
                               'status':payload.get('status'),'data_type':type(payload.get('data')).__name__})
        except Exception as error:
            shapes.append({'package':package,'error':type(error).__name__+': '+str(error)[:160]})
        output['response_shapes']=shapes
    Path('appstorespy-diagnostic.json').write_text(json.dumps(output,indent=2))
    print(json.dumps({k:v for k,v in output.items() if k!='results'}),flush=True)
    mismatches=[]
    for package,expected in sample.get('expected',{}).items():
        if package not in results:continue
        got=results[package]
        if got['state']!=expected['state'] or (expected['state']=='found' and got.get('release',{}).get('release_date')!=expected['release_date']):mismatches.append(package)
    if mismatches:raise RuntimeError('Known baseline mismatch: '+', '.join(mismatches))


if __name__=='__main__':main()
