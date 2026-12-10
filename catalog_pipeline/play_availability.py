"""Runner-side storefront fallback; errors never constitute removal evidence."""
import copy
import json
import time
import sqlite3
from contextlib import closing
from pathlib import Path
from http.client import HTTPException
from urllib.error import HTTPError
from .play import request_body, parse_response

DATA = json.loads((Path(__file__).resolve().parent.parent/'host/play-release-regions.json').read_text())
PREFERRED = ('US','GB','IN','BR','DE','JP','KR','ID','CA','AU')
REGIONS = tuple(dict.fromkeys(PREFERRED + tuple(DATA['regions'])))
CACHE_ROWS = 500000
EVIDENCE_TTL = 86400


def _cache(action, packages=(), saves=(), clears=()):
    """Optional resumability, never a reason to fail an otherwise valid batch.

    Connections are short-lived and cannot wait 30 seconds on the shared journal.
    Only unresolved, recent explicit absences survive; successful results clear them.
    """
    path=Path('collection.sqlite')
    if not path.is_file():return {}
    try:
        with closing(sqlite3.connect(path,timeout=.1)) as db, db:
            db.execute('CREATE TABLE IF NOT EXISTS availability_checks(package TEXT, region TEXT, version TEXT, checked_at INTEGER, PRIMARY KEY(package,region))')
            db.execute('CREATE INDEX IF NOT EXISTS availability_checks_age ON availability_checks(checked_at)')
            if action=='load':
                db.execute('DELETE FROM availability_checks WHERE checked_at<?',(int(time.time())-EVIDENCE_TTL,))
                excess=db.execute('SELECT COUNT(*) FROM availability_checks').fetchone()[0]-CACHE_ROWS
                if excess>0:
                    db.execute('DELETE FROM availability_checks WHERE rowid IN (SELECT rowid FROM availability_checks ORDER BY checked_at LIMIT ?)',(excess,))
                if clears:db.executemany('DELETE FROM availability_checks WHERE package=?',[(p,) for p in clears])
                result={}
                if packages:
                    marks=','.join('?' for _ in packages)
                    for p,r,at in db.execute('SELECT package,region,checked_at FROM availability_checks WHERE package IN ('+marks+') AND version=? AND checked_at>=?',(*packages,DATA['source_version'],int(time.time())-EVIDENCE_TTL)):
                        if r!='US' and r in REGIONS:result.setdefault(p,{})[r]=at
                return result
            if saves:db.executemany('INSERT OR REPLACE INTO availability_checks VALUES(?,?,?,?)',saves)
            if clears:db.executemany('DELETE FROM availability_checks WHERE package=?',[(p,) for p in clears])
    except sqlite3.Error:
        # Lost cache progress is safe: an incomplete proof remains unconfirmed.
        pass
    return {}


def seed_checks(games):
    """Resume explicit absence evidence supplied in the host's immutable snapshot."""
    now=int(time.time());saves=[]
    for game in games:
        package=game.get('package');e=game.get('country_availability')
        if isinstance(e,str):
            try:e=json.loads(e)
            except (ValueError,TypeError):continue
        if not isinstance(package,str) or not isinstance(e,dict) or e.get('schema')!=1 or e.get('package')!=package or e.get('version')!=DATA['source_version']:continue
        markets=e.get('markets')
        if not isinstance(markets,dict) or len(markets)>len(REGIONS):continue
        for region,row in markets.items():
            if not isinstance(row,dict):continue
            at=row.get('checked_at')
            if region in REGIONS and region!='US' and row.get('state')=='not_found' and type(at) is int and now-EVIDENCE_TTL<=at<=now:
                saves.append((package,region,DATA['source_version'],at))
    _cache('save',saves=saves)


def _evidence(package, markets):
    return {'schema':1,'package':package,'version':DATA['source_version'],'markets':markets}


def resolve(packages, initial, errors, deadline, url, opener, request_class,
            clock=time.monotonic, discovery=False):
    records = copy.deepcopy(initial)
    errors = dict(errors)
    absent = {p:{'US':records[p]['checked_at']} for p in packages
              if records.get(p,{}).get('availability') == 'removed'}
    partial = {p for p in packages if isinstance(records.get(p,{}).get('play'),dict)
               and not isinstance(records[p]['play'].get('install_count'),int)}
    live_us = {p for p,r in records.items() if isinstance(r.get('play'),dict)}
    cached=_cache('load',tuple(absent),clears=live_us)
    for p,checks in cached.items():absent[p].update(checks)
    pending = set(absent)
    for p in pending:
        records.pop(p, None)
        errors[p] = {'code':'play_country_unconfirmed'}
    pending.update(p for p in packages if p not in records)
    pending.update(partial)
    for region in REGIONS:
        if not pending or clock() >= deadline-1:break
        if region == 'US':continue
        batch = [p for p in packages if p in pending and region not in absent.get(p,{})]
        if not batch:continue
        try:
            req = request_class(url.replace('gl=US','gl='+region),data=request_body(batch),
                headers={'Content-Type':'application/x-www-form-urlencoded','User-Agent':'Mozilla/5.0'})
            at = int(time.time())
            with opener(req,timeout=min(10,max(1,deadline-clock()))) as response:
                chunks=[];size=0
                read=getattr(response,'read1',response.read)
                while True:
                    if clock()>=deadline:raise TimeoutError('Storefront budget exhausted')
                    chunk=read(min(65536,8_000_001-size))
                    if not chunk:break
                    chunks.append(chunk);size+=len(chunk)
                    if size>8_000_000:raise ValueError('Storefront response exceeds limit')
                body=b''.join(chunks)
            found, failed = parse_response(body,batch,at,discovery=discovery)
        except HTTPError as error:
            print(json.dumps({'phase':'play_request_failed','storefront':region,'error_class':type(error).__name__,'http_status':error.code,'packages':len(batch)}),flush=True)
            # Rate limits and outages are not regional absence; don't amplify them.
            if error.code==429 or error.code>=500:break
            continue
        except (OSError,HTTPException) as error:
            print(json.dumps({'phase':'play_request_failed','storefront':region,'error_class':type(error).__name__,'reason':str(error)[:300],'packages':len(batch)}),flush=True)
            break
        except (ValueError,TypeError):
            continue
        saves=[];clears=[]
        for package,row in found.items():
            if row.get('availability') == 'removed':
                if package in absent:
                    absent[package][region]=at
                    saves.append((package,region,DATA['source_version'],at))
                continue
            if package in partial:
                # Retain valid US metadata/rating/price. Supplement only installs.
                play=row.get('play',{})
                if isinstance(play.get('install_count'),int):
                    original=records[package]
                    for key in ('install_count','install_floor','install_display'):
                        original['play'].pop(key,None)
                        if key in play:original['play'][key]=play[key]
                    original['install_storefront']=region
                    original['install_checked_at']=at
                    original['country_availability']=_evidence(package,{
                        original.get('storefront','US'):{'state':'live','checked_at':original['play']['checked_at']},
                        region:{'state':'live','checked_at':at}})
                    pending.remove(package);clears.append(package)
                continue
            if row.get('availability')=='excluded':
                # Discovery still rejects verified non-game listings.
                records[package]=row
            else:
                row['storefront']=region
                row['play']['source']='Google Play · '+region
                row['country_availability']=_evidence(package,{region:{'state':'live','checked_at':at}})
                records[package]=row
            errors.pop(package,None)
            absent.pop(package,None)
            if isinstance(row.get('play'),dict) and not isinstance(row['play'].get('install_count'),int):
                partial.add(package)
            else:pending.remove(package)
            clears.append(package)
        _cache('save',saves=saves,clears=clears)
    cleared=[]
    for package in pending:
        evidence={r:at for r,at in absent.get(package,{}).items() if at>=int(time.time())-EVIDENCE_TTL}
        if set(evidence)==set(REGIONS):
            records[package]={'availability':'removed','checked_at':max(evidence.values()),
                'evidence':'play_rpc_not_found','country_availability':_evidence(package,
                {r:{'state':'not_found','checked_at':at} for r,at in evidence.items()})}
            errors.pop(package,None);cleared.append(package)
        elif package in absent:
            errors[package]={'code':'play_country_unconfirmed',
                'country_availability':_evidence(package,{r:{'state':'not_found','checked_at':at} for r,at in evidence.items()})}
    _cache('save',clears=cleared)
    if absent or pending:
        print(json.dumps({'phase':'country_availability','requested':len(packages),
            'fallback_found':sum('storefront' in r or 'install_storefront' in r for r in records.values()),
            'removed':sum(r.get('availability')=='removed' for r in records.values()),
            'unconfirmed':len(errors)}),flush=True)
    return records,errors
