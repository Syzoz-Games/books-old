from .play_transport import open_play
"""Refresh only already saved, due non-US storefront scores in bounded batches."""
from http.client import HTTPException
import json
import math
import re
import time
from urllib.parse import urlencode
from urllib.request import Request, urlopen
from .play import nested, request_body


def parse_market_response(body, packages, code, checked_at):
    records, errors, seen = {}, {}, set()
    for line in body.splitlines():
        if not line.startswith(b'[['):
            continue
        for row in json.loads(line):
            if not isinstance(row, list) or len(row) < 7 or row[:2] != ['wrb.fr', 'Ws7gDc']:
                continue
            package = row[6]
            if not isinstance(package, str) or package not in packages:
                continue
            if package in seen:
                raise ValueError('Duplicate country rating identity')
            seen.add(package)
            try:
                data = json.loads(row[2])
                if nested(data, 1, 3, '12', 0, 0) != package:
                    raise ValueError('Country rating identity mismatch')
                values = nested(data, 1, 2)
                if not isinstance(values, list):
                    raise ValueError('Missing country rating projection')
                rating = nested(values, 51)
                if rating is None or isinstance(rating, dict):
                    rating = nested(values, -1, '52')
                score, count = nested(rating, 0, 1), nested(rating, 2, 1)
                if count is not None and (type(count) is not int or count < 0):
                    raise ValueError('Invalid country rating count')
                if score is not None and (type(score) not in (int, float) or not math.isfinite(score) or not 0 <= score <= 5):
                    raise ValueError('Invalid country rating score')
                if count == 0:
                    if score not in (None, 0):
                        raise ValueError('Conflicting country zero-review score')
                    value = {'code':code, 'rating':None, 'status':'not_rated'}
                elif score is not None and 1 <= score <= 5:
                    value = {'code':code, 'rating':float(score), 'status':'ok'}
                else:
                    raise ValueError('Missing verified country rating observation')
                records[package] = value
            except (ValueError, TypeError, IndexError, KeyError):
                errors[package] = 'Country rating unavailable'
    for package in packages:
        if package not in records:
            errors.setdefault(package, 'Country rating unavailable')
    return records, errors


def fetch_market(packages, code, timeout=10):
    request_body(packages)  # Shared package/count validation; US canonical path is separate.
    if not isinstance(code, str) or not re.fullmatch(r'[A-Z]{2}', code) or code == 'US':
        raise ValueError('Invalid non-US rating market')
    calls=[['Ws7gDc',json.dumps([None,None,[[52]],None,None,[[package,7]]]),None,package] for package in packages]
    body=urlencode({'f.req':json.dumps([calls],separators=(',',':'))}).encode()
    request=Request('https://play.google.com/_/PlayStoreUi/data/batchexecute?rpcids=Ws7gDc&hl=en&gl='+code+'&rt=c',data=body,headers={'Content-Type':'application/x-www-form-urlencoded','User-Agent':'Mozilla/5.0'})
    at=int(time.time())
    with open_play(request,timeout=timeout,opener=urlopen) as response:raw=response.read(2_000_001)
    if len(raw)>2_000_000:raise ValueError('Country rating response exceeds limit')
    rows,errors=parse_market_response(raw,packages,code,at)
    return rows,errors,at


def enrich_market_ratings(records, due, deadline, clock=time.monotonic, fetch=fetch_market):
    """Failed optional scores preserve saved data, with explicit deferred receipt counts."""
    groups={}
    for package, row in records.items():
        if row.get('availability') == 'removed':continue
        codes=due.get(package, [])
        if not isinstance(codes,list) or len(codes)>32 or len(set(codes))!=len(codes) or any(not isinstance(code,str) or not re.fullmatch(r'[A-Z]{2}',code) or code=='US' for code in codes):
            raise ValueError('Invalid claimed country rating markets')
        for code in codes:groups.setdefault(code,[]).append(package)
    attached={};failed=0
    for code,packages in sorted(groups.items()):
        remaining=list(packages);found={};at=int(time.time())
        for attempt in range(2):
            if not remaining or clock()>=deadline-20:break
            try:rows,errors,observed=fetch(remaining,code,timeout=min(10,deadline-clock()-15))
            except (OSError,ValueError,HTTPException):continue
            if set(rows)-set(remaining) or set(errors)-set(remaining) or set(rows)&set(errors):raise ValueError('Invalid country rating response coverage')
            for package,row in rows.items():found[package]={**row,'checked_at':observed}
            remaining=[package for package in remaining if package not in rows]
        for package in packages:
            row=found.get(package)
            if row is None:
                row={'code':code,'rating':None,'status':'unavailable','checked_at':at};failed+=1
            attached.setdefault(package,[]).append(row)
    for package,rows in attached.items():records[package]['market_ratings']=rows
    if failed:print(f'::warning::{failed} saved country-rating observations deferred; prior values preserved.',flush=True)
    return records
