"""Read-only GitHub diagnostic of actual failed identities; no host credentials."""
import argparse
from collections import Counter
import json
from pathlib import Path
import time
from .appstorespy import fetch_releases, CONCURRENCY, PageData, URL, MAX_BODY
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
        for suffix in ('', '?hl=en'):
            try:
                req=Request(URL.format(package)+suffix,headers={'User-Agent':'Mozilla/5.0','Accept':'text/html'})
                with urlopen(req,timeout=10) as response:
                    page=PageData();page.feed(response.read(MAX_BODY+1).decode())
                    data=json.loads(''.join(page.parts));props=data.get('props',{}).get('pageProps',{})
                    app=((props.get('data') or {}).get('app') or {})
                    shapes.append({'package':package,'query':suffix,'status':response.status,
                                   'prop_keys':list(props),
                                   'page_error':({k:v for k,v in props['error'].items() if k in ('code','message','status','name')} if isinstance(props.get('error'),dict) else str(props.get('error'))[:200]),
                                   'data_type':type(props.get('data')).__name__,
                                   'notFound':props.get('notFound') if isinstance(props.get('notFound'),(bool,type(None))) else type(props.get('notFound')).__name__,
                                   'app_id':app.get('id'),'released':app.get('released'),
                                   'cache':response.headers.get('cf-cache-status'),'age':response.headers.get('age')})
            except Exception as error:
                shapes.append({'package':package,'query':suffix,'error':type(error).__name__+': '+str(error)[:160]})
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
