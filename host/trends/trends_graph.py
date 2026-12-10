"""Validate untrusted Studio graphs before interpolating node identifiers in SQL."""
import math
import re
from datetime import date
SOURCE_TYPES = {'wishlists','installs','sales','releases','growth','newest','most_rated'}
CATALOG_TYPES = {'catalog','platform','country','availability','engine','date_range','catalog_category','sort'}
FILTER_TYPES = {'release_filter','category','keywords','reviews','limit','merge'} | (CATALOG_TYPES - {'catalog'})
ORDERS = {'all','title','title_desc','created','oldest','upcoming','new_free','top_free','new_paid','top_paid','steam_wishlists','steam_new','steam_sales','installs_desc','installs_asc','rating_count_desc','rating_desc','rating_asc','growth','new_growth'}

def validate_options(o):
    terms=o.get('terms',[])
    if not isinstance(terms,list) or len(terms)>20 or any(not isinstance(t,str) or len(t)>100 or '\0' in t for t in terms):raise ValueError('Use up to 20 keywords of at most 100 characters')
    if o.get('match','any') not in ('any','all') or o.get('field','title') not in ('title','search'):raise ValueError('Invalid keyword options')
    terms=[t.strip() for t in terms if t.strip()]
    if not terms:raise ValueError('Add at least one keyword')
    return terms

def catalog_request(kind,o):
    keys={'catalog':{'platform','availability','category','engine','countries','from','to','q','order'},'platform':{'platform'},'availability':{'availability'},'country':{'countries'},'engine':{'engine'},'date_range':{'from','to'},'catalog_category':{'category'},'sort':{'order'}}[kind]
    r={'order':'all','platform':'all'}
    for k in keys:
        if k in o:
            if not isinstance(o[k],str) or len(o[k])>330 or '\0' in o[k]:raise ValueError('Invalid '+k+' filter')
            r[k]=o[k]
    if r['order'] not in ORDERS:raise ValueError('Invalid catalog order')
    if r['platform'] not in ('all','windows','mobile'):raise ValueError('Invalid platform')
    if r.get('availability','all') not in ('all','live','removed'):raise ValueError('Invalid availability')
    if r['order'].startswith('steam_') or r.get('engine'):r['platform']='windows'
    if r['order'] in ('growth','new_growth'):
        if r['platform']=='windows':raise ValueError('Install growth requires mobile games')
        r['platform']='mobile'
    for k in ('from','to'):
        if r.get(k):
            if not re.fullmatch(r'\d{4}-\d{2}-\d{2}',r[k]):raise ValueError('Invalid date')
            date.fromisoformat(r[k])
    if r.get('from') and r.get('to') and r['from']>r['to']:raise ValueError('Release date range is reversed')
    if len(r.get('q','').encode())>200:raise ValueError('Search is too long')
    return r

def validate(plan):
    if not isinstance(plan,dict) or plan.get('version')!=3:raise ValueError('Unsupported board version')
    ns,edges=plan.get('nodes'),plan.get('edges')
    if not isinstance(ns,list) or not 1<=len(ns)<=24 or not isinstance(edges,list) or len(edges)>64:raise ValueError('Use 1–24 blocks and up to 64 connections')
    nodes={}
    for n in ns:
        if not isinstance(n,dict):raise ValueError('Invalid block')
        id=n.get('id');kind=n.get('type');o=n.get('options',{})
        if not isinstance(id,str) or not re.fullmatch('[a-z][a-z0-9_]{0,39}',id) or id in nodes or kind not in SOURCE_TYPES|FILTER_TYPES|{'catalog','output'}:raise ValueError('Invalid or duplicate block')
        if not isinstance(o,dict):raise ValueError('Invalid block settings')
        for k in ('x','y'):
            if not isinstance(n.get(k),(float,int)) or isinstance(n[k],bool) or not math.isfinite(n[k]):raise ValueError('Invalid block position')
        def number(k,default,lo,hi,integer=False):
            v=o.get(k,default)
            if isinstance(v,bool) or not isinstance(v,(int,float)) or not math.isfinite(v) or not lo<=v<=hi or (integer and int(v)!=v):raise ValueError('Invalid '+k)
        if kind=='limit':number('count',100,1,10000000,True)
        if kind=='reviews':number('rating',4,0,5);number('reviews',100,0,1000000000,True)
        if kind=='release_filter':
            number('days',90,1,3650,True)
            if o.get('state','recent') not in ('recent','upcoming','next','released'):raise ValueError('Invalid release window')
        if kind=='category' and (not isinstance(o.get('value',''),str) or len(o.get('value',''))>100):raise ValueError('Invalid category')
        if o.get('order','primary') not in ('primary','secondary') and kind not in CATALOG_TYPES:raise ValueError('Invalid ranking mode')
        if kind in ('output','merge') and (o.get('mode','balanced') not in ('balanced','priority') or o.get('view','groups')!='groups'):raise ValueError('Invalid output settings')
        if kind in CATALOG_TYPES:catalog_request(kind,o)
        nodes[id]=n
    outputs=[id for id,n in nodes.items() if n['type']=='output']
    if len(outputs)!=1:raise ValueError('Keep one result block')
    inputs={id:[] for id in nodes};seen=set()
    for e in edges:
        if not isinstance(e,list) or len(e)!=2 or any(not isinstance(x,str) or x not in nodes for x in e):raise ValueError('Invalid connection')
        a,b=e
        if a==b or (a,b) in seen or nodes[a]['type']=='output':raise ValueError('Invalid connection')
        seen.add((a,b));inputs[b].append(a)
    order=[];visiting=set();visited=set()
    def visit(id):
        if id in visiting:raise ValueError('Connections cannot form a loop')
        if id in visited:return
        visiting.add(id)
        for p in inputs[id]:visit(p)
        visiting.remove(id);visited.add(id);order.append(id)
    for id in nodes:visit(id)
    active=set()
    def mark(id):
        if id in active:return
        active.add(id)
        for p in inputs[id]:mark(p)
    out=outputs[0];mark(out)
    if not inputs[out]:raise ValueError('Connect a source to Trend results')
    for id in active:
        n=nodes[id]
        if n['type'] in FILTER_TYPES and not inputs[id]:raise ValueError(n['type']+' needs an input')
        if n['type']=='keywords':validate_options(n.get('options',{}))
    return nodes,inputs,[id for id in order if id in active],out
