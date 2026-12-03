"""Anonymous Steam collector. Website owns durable checkpoints; no empty-gap stop."""
import http.client
import ssh_transport
import random
import argparse,base64,gzip,json,os,re,time,unicodedata,urllib.request,urllib.error,urllib.parse
from pathlib import Path
from contextlib import nullcontext
from datetime import datetime,timezone
from steam.client import SteamClient
from steam.enums import EResult
from gevent import Timeout
MAX_APP_ID=2**32-1
from catalog_pipeline.steam_fields import (bbcode_text, normalize, owner_fields, parse_store_tags, public_size, public_update, review_fields, store_asset, store_detail_json, store_json_fields, timestamp)
class BatchDataError(ValueError):pass
class CheckpointUnavailable(RuntimeError):pass
class NoRedirect(urllib.request.HTTPRedirectHandler):
 def redirect_request(self,*args,**kw):return None
class Transport:
 def __init__(self,url,token,local=None,retry_seconds=60,deadline=None):self.url=url;self.token=token;self.local=Path(local) if local else None;self.retry_seconds=retry_seconds;self.deadline=deadline
 def call(self,action,**kw):
  data=dict(action=action,**kw)
  if self.local:
   self.local.mkdir(parents=True,exist_ok=True);p=self.local/'checkpoint.json';old=json.loads(p.read_text()) if p.exists() else {}
   if action=='state':return old
   if action=='batch':
    with (self.local/'batches.jsonl').open('a') as f:f.write(json.dumps(data)+'\n')
   state=kw.get('state',old);temp=p.with_suffix('.tmp');temp.write_text(json.dumps(state));temp.replace(p);return state
  req=urllib.request.Request(self.url,wire_json(data),{'Content-Type':'application/json','X-Steam-Token':self.token})
  deadline=min(time.monotonic()+self.retry_seconds,self.deadline or float('inf'));attempt=0;reason='No response'
  while True:
   remaining=deadline-time.monotonic()
   if remaining<=0:raise CheckpointUnavailable(f'Catalog checkpoint {action} deferred after retry budget: {reason}')
   attempt+=1
   try:
    if ssh_transport.enabled():return ssh_transport.request(data,self.token,min(25,remaining))
    with urllib.request.build_opener(NoRedirect).open(req,timeout=min(25,remaining)) as r:
     raw=r.read();kind=r.headers.get('Content-Type','').split(';',1)[0].lower()
    try:reply=json.loads(raw)
    except (ValueError,UnicodeError):
     reason=f'HTTP 200 returned {kind or "unknown content type"}, {len(raw)} bytes instead of JSON'
    else:
     if not isinstance(reply,dict):raise RuntimeError('Catalog checkpoint response must be a JSON object')
     if 'error' in reply:raise RuntimeError('Catalog checkpoint returned an application error')
     return reply
   except urllib.error.HTTPError as e:
    e.close()
    if action in ('batch','parallel-batch') and e.code in (400,413,422):raise BatchDataError('Batch rejected: HTTP '+str(e.code)) from None
    if e.code not in (408,425,429) and e.code<500:raise RuntimeError('Catalog checkpoint rejected: HTTP '+str(e.code)) from None
    reason='HTTP '+str(e.code)
   except (OSError,http.client.HTTPException) as e:
    reason=type(e).__name__
   remaining=deadline-time.monotonic()
   if remaining<=0:raise CheckpointUnavailable(f'Catalog checkpoint {action} deferred after retry budget: {reason}')
   # Retry the exact request/session/chunk, so a lost reply cannot skip data.
   if attempt==1:print(f'::warning::Catalog checkpoint {action}: {reason}; retrying for at most {self.retry_seconds} seconds.',flush=True)
   time.sleep(min(remaining,min(12,2**min(attempt,4))+random.uniform(0,1)))

def wire_json(value):
 return json.dumps(value,ensure_ascii=False,separators=(',',':'),allow_nan=False).encode('utf-8')
def send_catalog_batch(tr,previous,state,records,details,audit,max_body=5500000,max_details=4000000,max_detail=2000000):
 # Validate and partition before sending. Only the last chunk commits the new
 # scan cursor/counters; earlier writes replay safely after an interrupted send.
 byid={row['appid']:row for row in details}
 if len(byid)!=len(details) or not set(byid).issubset({row['appid'] for row in records}):raise BatchDataError('Unmatched or duplicate detail document')
 interim=dict(previous)
 for key in ('run_id','status','phase','heartbeat','batch_from','batch_to'):
  if key in state:interim[key]=state[key]
 base=max(len(wire_json(dict(action='batch',state=checkpoint,records=[],details=[],audit=audit))) for checkpoint in (interim,state))
 chunks=[];rows=[];docs=[];body_size=base;detail_size=2
 for row in records:
  detail=byid.get(row['appid']);row_bytes=len(wire_json(row));doc_bytes=len(wire_json(detail)) if detail is not None else 0
  # PHP validators may escape non-ASCII/slashes when measuring decoded docs.
  measured=len(json.dumps(detail,separators=(',',':'),ensure_ascii=True).replace('/','\\/').encode()) if detail is not None else 0
  if measured>max_detail:raise BatchDataError('One detail document exceeds the receiver limit')
  extra=row_bytes+(1 if rows else 0)+doc_bytes+(1 if detail is not None and docs else 0)
  extra_detail=measured+(1 if detail is not None and docs else 0)
  if rows and (body_size+extra>max_body or detail_size+extra_detail>max_details):
   chunks.append((rows,docs));rows=[];docs=[];body_size=base;detail_size=2;extra=row_bytes+doc_bytes;extra_detail=measured
  if body_size+extra>max_body or detail_size+extra_detail>max_details:raise BatchDataError('One catalog record exceeds the receiver limit')
  rows.append(row);body_size+=extra;detail_size+=extra_detail
  if detail is not None:docs.append(detail)
 if rows or not chunks:chunks.append((rows,docs))
 for index,(rows,docs) in enumerate(chunks):tr.call('batch',state=state if index==len(chunks)-1 else interim,records=rows,details=docs,audit=audit)
 return len(chunks)
def initial():return {'cursor':1,'scan_pass':1,'change_number':0,'pending_changes':[],'change_target':0,'failed_batches':[],'scanned_ids':0,'unknown_ids':0,'restricted_records':0,'transport_failures':0,'status':'ready'}
STORE_TAG_NAMES=None
STORE_DATA_REQUEST={'include_release':True,'include_basic_info':True,'include_assets':True,'include_platforms':True,'include_reviews':True,'include_tag_count':20,'include_screenshots':True,'include_trailers':True,'include_full_description':True,'include_best_purchase_option':True}
def store_tag_names(deadline=None):
 global STORE_TAG_NAMES
 if STORE_TAG_NAMES is not None:return STORE_TAG_NAMES
 STORE_TAG_NAMES={};remaining=15 if deadline is None else deadline-time.monotonic()
 if remaining<=1:return STORE_TAG_NAMES
 try:
  url='https://api.steampowered.com/IStoreService/GetTagList/v1/?'+urllib.parse.urlencode({'input_json':json.dumps({'language':'english'})})
  timeout=min(15,remaining)
  with Timeout(timeout,OSError('Tag dictionary timed out')):
   with urllib.request.urlopen(url,timeout=timeout) as response:raw=response.read(1000001)
  if len(raw)>1000000:raise ValueError('Tag dictionary too large')
  STORE_TAG_NAMES=parse_store_tags(json.loads(raw))
 except urllib.error.HTTPError as error:error.close()
 except (OSError,ValueError):pass
 return STORE_TAG_NAMES
def owner_estimates(record):
 return {key:record[key] for key in ('appid','installs','installs_max','installs_estimated','installs_source','installs_checked_at')}

def store_free_status(appid,deadline=None):
 from catalog_pipeline.steam_free import store_free_status as explicit_free_status
 return explicit_free_status(appid,deadline,timeout_context=Timeout)
def fetch_engines(records, deadline, allow_fallbacks=True):
    games = {r['appid']: r for r in records if r.get('type') == 'game'}
    ids = list(games)
    for start in range(0, len(ids), 80):
        remaining = deadline - time.monotonic()
        if remaining < 1:
            break
        batch = ids[start:start + 80]
        values = ' '.join(json.dumps(str(i)) for i in batch)
        query = ('SELECT DISTINCT ?id ?name WHERE { VALUES ?id { ' + values +
                 ' } ?game wdt:P1733 ?id ; wdt:P408 ?engine . '
                 '?engine rdfs:label ?name . FILTER(LANG(?name)="en") } ORDER BY ?id ?name')
        url = 'https://query.wikidata.org/sparql?' + urllib.parse.urlencode({'query': query, 'format': 'json'})
        req = urllib.request.Request(url, headers={'User-Agent': 'SyzozPlay/1.0 (https://syzoz.com/chart/)'})
        try:
            with urllib.request.urlopen(req, timeout=min(8, remaining)) as response:
                bindings = json.load(response)['results']['bindings']
            for row in bindings:
                appid = int(row['id']['value'])
                name = row['name']['value']
                if appid in batch and isinstance(name,str) and 0 < len(name) <= 80 and name.isprintable():
                    labels = games[appid].get('architectures') or []
                    if name not in labels and len(labels) < 20:
                        games[appid]['architectures'] = labels + [name]
        except (OSError, http.client.HTTPException, ValueError, TypeError, KeyError):
            break

    if not allow_fallbacks:
        return
    missing = [r for r in games.values() if not r.get('architectures')]
    for start in range(0, len(missing), 20):
        remaining = deadline - time.monotonic()
        if remaining < 1:
            break
        batch = missing[start:start + 20]
        indexed = {str(r['appid']): r for r in batch}
        titles = sorted({title for r in batch for title in (r['name'], r['name'].title()) if '|' not in title})
        params = {'action':'query', 'format':'json', 'prop':'revisions', 'rvprop':'content',
                  'rvslots':'main', 'redirects':1, 'titles':'|'.join(titles)}
        req = urllib.request.Request('https://www.pcgamingwiki.com/w/api.php?' + urllib.parse.urlencode(params),
                                     headers={'User-Agent':'SyzozPlay/1.0 (https://syzoz.com/chart/)'})
        try:
            with urllib.request.urlopen(req, timeout=min(8, remaining)) as response:
                pages = json.load(response)['query']['pages']
            for page in pages.values():
                for rev in page.get('revisions', []):
                    content = rev['slots']['main']['*']
                    identity = re.search(r'(?im)^\|steam appid\s*=\s*(\d+)[ \t]*$', content)
                    if identity and identity[1] in indexed:
                        names = re.findall(r'(?i)\{\{Infobox game/row/engine\|([^|{}\n]{1,80})(?:\||\}\})', content)
                        labels = list(dict.fromkeys(n.strip() for n in names if n.strip().isprintable() and n.strip()))
                        if labels:
                            indexed[identity[1]]['architectures'] = labels[:20]
        except (OSError, http.client.HTTPException, ValueError, TypeError, KeyError):
            continue

    for row in games.values():
        if row.get('architectures') or not row.get('coming_soon'):
            continue
        remaining = deadline - time.monotonic()
        if remaining < 1:
            break
        params = {'appid': row['appid'], 'count': 30, 'feeds': 'steam_community_announcements'}
        url = 'https://api.steampowered.com/ISteamNews/GetNewsForApp/v2/?' + urllib.parse.urlencode(params)
        try:
            with urllib.request.urlopen(url, timeout=min(6, remaining)) as response:
                news = json.load(response)['appnews']
            if news.get('appid') != row['appid']:
                continue
            for article in news.get('newsitems', []):
                if article.get('feedname') != 'steam_community_announcements' or article.get('appid') != row['appid']:
                    continue
                declaration = re.search(r"(?i)we(?:['’]re| are) developing (?:this|the game) (?:in|using) (Unity|Unreal Engine(?: [45])?|Godot)\b", article.get('contents',''))
                if declaration:
                    row['architectures'] = [declaration[1]]
                    break
        except (OSError, http.client.HTTPException, ValueError, TypeError, KeyError):
            continue

def store_dates(records,deadline=None,tag_names=None,include_details=False):
 # Commerce applies to every named game, including records already dated by PICS.
 # Missing StoreBrowse flags use a bounded explicit Store-listing fallback.
 games=[r for r in records if r['type']=='game'];details=[]
 for start in range(0,len(games),100):
  rows=games[start:start+100];payload={'ids':[{'appid':r['appid']} for r in rows],'context':{'language':'english','country_code':'US'},'data_request':dict(STORE_DATA_REQUEST)}
  remaining=25 if deadline is None else deadline-time.monotonic()
  if remaining<=1:
   for r in games[start:]:r['store_retry']=True
   break
  request_timeout=min(25,remaining)
  url='https://api.steampowered.com/IStoreBrowseService/GetItems/v1/?'+urllib.parse.urlencode({'input_json':json.dumps(payload)})
  try:
   with (Timeout(request_timeout,OSError('Store request timed out')) if deadline is not None else nullcontext()):
    with urllib.request.urlopen(url,timeout=request_timeout) as response:d=json.load(response)
   byid={r['appid']:r for r in rows}
   for a in d.get('response',{}).get('store_items',[]):
    # Store aliases can share an AppID. Match each requested listing once.
    listing_id=a.get('id',a.get('appid'))
    r=byid.get(listing_id)
    if not r or a.get('success')!=1:continue
    del byid[listing_id]
    platforms=a.get('platforms')
    if isinstance(platforms,dict):r['windows']=platforms.get('windows') is True
    is_free=a.get('is_free')
    if 'is_free' not in a:
     is_free=store_free_status(r['appid'],deadline)
     if is_free is None:r['store_retry']=True
    if type(is_free) is bool:r['is_free']=is_free
    basic=a.get('basic_info');basic=basic if isinstance(basic,dict) else {};description=basic.get('short_description')
    if isinstance(description,str) and 0<len(description.strip())<=50000 and '\x00' not in description and not any(0xD800<=ord(c)<=0xDFFF for c in description):r['description']=description.strip()
    categories=a.get('categories');features=categories.get('feature_categoryids') if isinstance(categories,dict) else None
    if isinstance(features,list) and all(type(i) is int and 0<=i<=MAX_APP_ID for i in features):r['iap']=35 in features
    # A free game's optional upgrade/edition is not the base-game price.
    purchase=a.get('best_purchase_option');price=purchase.get('formatted_final_price') if isinstance(purchase,dict) else None
    if is_free is True:r['price']='0'
    elif isinstance(price,str) and 0<len(price.strip())<=200 and not any(ord(c)<32 or 0xD800<=ord(c)<=0xDFFF for c in price):r['price']=price.strip()
    rel=a.get('release') or {};released=timestamp(rel.get('steam_release_date'));original=timestamp(rel.get('original_release_date'))
    # StoreBrowse reports the current public date; PICS can retain a planned date after launch.
    if released:
     now=datetime.now(timezone.utc).timestamp()
     listed_as_released=rel.get('is_coming_soon',r.get('coming_soon')) is False
     if not r['release_ts'] or (listed_as_released and released<=now<r['release_ts']):
      r['release_ts']=released
    if original:r['original_release_ts']=original
    if type(rel.get('is_coming_soon')) is bool:r['coming_soon']=rel['is_coming_soon']
    assets=a.get('assets');assets=assets if isinstance(assets,dict) else {};image_hash=assets.get('community_icon')
    if not str(r.get('icon') or '').endswith('.ico') and isinstance(image_hash,str) and len(image_hash)==40 and all(x in '0123456789abcdef' for x in image_hash.lower()):r['icon']='https://cdn.akamai.steamstatic.com/steamcommunity/public/images/apps/'+str(r['appid'])+'/'+image_hash.lower()+'.jpg'
    developer_rows=basic.get('developers');developers=', '.join(x['name'] for x in developer_rows if isinstance(x,dict) and isinstance(x.get('name'),str))[:500] if isinstance(developer_rows,list) else ''
    if developers:r['developer']=developers
    if any(key in a for key in ('reviews','tagids','tags')):
     if tag_names is None:tag_names=store_tag_names(deadline)
     r.update(store_json_fields(a,tag_names,int(time.time())))
    if include_details:details.append(store_detail_json(r,a,int(time.time())))
  except (OSError,ValueError):
   for r in rows:r['store_retry']=True
  if deadline is None:time.sleep(.5)
  elif deadline-time.monotonic()>.5:time.sleep(.5)
 return details
def owner_phase(tr,state,deadline,engine_seconds=0):
 # Refill from saved records until the bounded budget ends, independent of PICS.
 # One shared timer spans every page: SteamSpy appdetails starts <= once/second.
 totals={'collected':0,'failed':0,'deferred':0};seen=set();next_request=0.0;engine_left=max(0,engine_seconds)
 while deadline-time.monotonic()>1:
  reply=tr.call('owner-candidates',limit=50);candidates=reply.get('records') if isinstance(reply,dict) else None
  if not isinstance(candidates,list) or len(candidates)>50:raise RuntimeError('Invalid ownership candidates response')
  ids=[r.get('appid') if isinstance(r,dict) else None for r in candidates]
  if any(type(i) is not int or not 1<=i<=MAX_APP_ID for i in ids) or len(set(ids))!=len(ids):raise RuntimeError('Invalid ownership candidate IDs')
  candidates=[r for r in candidates if r['appid'] not in seen]
  if not candidates:break
  seen.update(r['appid'] for r in candidates)
  # Ratings are independent of SteamSpy's stale/missing ownership response.
  try:
   from steam_releases import refresh_ratings
   refresh_ratings(tr,[r['appid'] for r in candidates],deadline)
  except (OSError,ValueError,RuntimeError) as error:
   print(f'::warning::Steam ratings deferred ({type(error).__name__}); continuing owner estimates.',flush=True)
  engines=[]
  if engine_left>1 and deadline-time.monotonic()>2:
   pending=[dict(appid=r['appid'],type='game',name=r['name'],coming_soon=False,architectures=None) for r in candidates if r.get('engine_due') is True and isinstance(r.get('name'),str) and r['name']]
   if pending:
    before=time.monotonic();fetch_engines(pending,min(deadline-1,before+engine_left));engine_left=max(0,engine_left-(time.monotonic()-before))
    engines=[{'appid':r['appid'],'architectures':r.get('architectures') or None,'checked_at':int(time.time())} for r in pending]
  records=[];games=[];failed=[];stopped=False;attempted=0
  for candidate in candidates:
   if candidate.get('owners_due') is False:continue
   appid=candidate['appid'];wait=max(0.0,next_request-time.monotonic())
   if deadline-time.monotonic()<=wait+1:break
   if wait:time.sleep(wait)
   remaining=deadline-time.monotonic()
   if remaining<=1:break
   timeout=min(8.0,remaining);next_request=time.monotonic()+1.0;attempted+=1
   try:
    url='https://steamspy.com/api.php?'+urllib.parse.urlencode({'request':'appdetails','appid':appid})
    with Timeout(timeout,OSError('Ownership request timed out')):
     with urllib.request.urlopen(url,timeout=timeout) as response:raw=response.read(1000001)
    if len(raw)>1000000:raise ValueError('Ownership response too large')
    checked_at=int(time.time());record=owner_estimates(owner_fields(appid,json.loads(raw),checked_at))
    for key in ('rating','rating_count','rating_source','rating_checked_at'):record.pop(key,None)
    records.append(record);games.append({'package':'steam:'+str(appid),'revision':checked_at,'points':[{'observed_at':checked_at,'total_installs':record['installs'],'period':1}]})
   except urllib.error.HTTPError as error:
    failed.append(appid);code=error.code;error.close()
    if code in (403,429,503):stopped=True;break
   except (OSError,ValueError,OverflowError):failed.append(appid)
  if records or failed or engines:
   state.update(status='running',phase='owners',heartbeat=int(time.time()));payload={'state':state,'records':records,'failed_appids':failed}
   if games:payload['install_history']={'schema':1,'mode':'merge','games':games}
   if engines:payload['engine_records']=engines
   tr.call('owners',**payload)
  totals['collected']+=len(records);totals['failed']+=len(failed)
  deferred=sum(r.get('owners_due') is not False for r in candidates)-attempted;totals['deferred']+=deferred
  print(json.dumps({'phase':'enrichment','owners_saved':len(records),'owners_failed':len(failed),'engines_saved':sum(bool(r['architectures']) for r in engines),'engines_checked':len(engines),'deferred':deferred}),flush=True)
  if stopped or deferred or (not records and not failed and not engines):break
 return totals

def store_catalog_page(start, deadline, count=100, include_listings=False, select_ids=None):
 if type(start) is not int or start<0 or type(count) is not int or not 1<=count<=100:raise ValueError('Invalid Store catalog page')
 payload={'query_name':'syzoz_public_catalog_listing_v1','query':{'start':start,'count':count,'sort':2,'filters':{'type_filters':{'include_games':True}}},'context':{'language':'english','country_code':'US'},'data_request':{'include_basic_info':True}}
 remaining=deadline-time.monotonic()
 if remaining<=2:raise RuntimeError('Store catalog deadline reached')
 url='https://api.steampowered.com/IStoreQueryService/Query/v1/?'+urllib.parse.urlencode({'input_json':json.dumps(payload)})
 with urllib.request.urlopen(url,timeout=min(25,remaining-1)) as response:doc=json.load(response)
 response=doc.get('response') if isinstance(doc,dict) else None
 items=response.get('store_items') if isinstance(response,dict) else None
 metadata=response.get('metadata') if isinstance(response,dict) else None
 total=metadata.get('total_matching_records') if isinstance(metadata,dict) else None
 if isinstance(total,str) and total.isascii() and total.isdecimal():total=int(total)
 if not isinstance(items,list) or len(items)>count or type(total) is not int or total<0:raise RuntimeError('Invalid Store catalog response')
 if not items and start<total:raise RuntimeError('Store catalog returned an incomplete page')
 records=[];seen=set();listings=[];listing_ids=set()
 for item in items:
  appid=item.get('appid',item.get('id')) if isinstance(item,dict) else None
  listing_id=item.get('id') if isinstance(item,dict) else None
  if type(listing_id) is not int or not 1<=listing_id<=MAX_APP_ID or listing_id in listing_ids:raise RuntimeError('Invalid or duplicate Store listing identity')
  if item.get('success')!=1 or type(item.get('type')) is not int or item['type']<0 or item.get('item_type')!=0 or type(appid) is not int or not 1<=appid<=MAX_APP_ID or not isinstance(item.get('name'),str):raise RuntimeError('Invalid Store game identity')
  # The published query includes unnamed games and non-game apps despite its
  # games filter. Audit their listing identities without inventing game rows.
  listing={'id':listing_id,'appid':appid};listing_ids.add(listing_id);listings.append(listing)
  if item['type']!=0 or not item['name'].strip():
   listing.update(outcome='non_game' if item['type']!=0 else 'unnamed',app_type=item['type'])
   continue
  if appid in seen:continue
  seen.add(appid);records.append(normalize(appid,{'common':{'name':item['name'],'type':'game'}}))
 if [r['id'] for r in listings]!=sorted(r['id'] for r in listings):raise RuntimeError('Store catalog order changed; page retained for retry')
 if select_ids is not None:
  candidates=[r['appid'] for r in records];needed=select_ids(candidates)
  if not isinstance(needed,list) or any(type(i) is not int for i in needed) or len(set(needed))!=len(needed) or not set(needed).issubset(candidates):raise RuntimeError('Invalid saved-game selection; page retained for retry')
  needed=set(needed);records=[r for r in records if r['appid'] in needed]
 details=store_dates(records,deadline=deadline,include_details=True)
 if {r['appid'] for r in records}!={r['appid'] for r in details}:raise RuntimeError('Store catalog details incomplete; page retained for retry')
 next_start=start+len(items)
 result=(records,details,next_start,total,next_start>=total)
 return (*result,listings) if include_listings else result

def scan_store_catalog(tr, state, deadline):
 if state.get('store_catalog_sort')!=2:state.update(store_catalog_start=0,store_catalog_complete=False,store_catalog_sort=2)
 if state.get('store_catalog_complete'):
  state.update(store_catalog_start=0,store_catalog_complete=False)
 state.setdefault('store_catalog_start',0)
 while deadline-time.monotonic()>30:
  previous=json.loads(json.dumps(state));start=state['store_catalog_start'];uploading=False
  try:
   records,details,next_start,total,done=store_catalog_page(start,deadline)
   if records:fetch_engines(records,deadline)
   ids=[r['appid'] for r in records]
   state.update(status='running',phase='store_catalog',heartbeat=int(time.time()),store_catalog_start=next_start,store_catalog_total=total,store_catalog_complete=done)
   state.pop('last_error',None)
   if records:
    state.update(batch_from=min(ids),batch_to=max(ids))
    audit=base64.b64encode(gzip.compress(json.dumps({'unknown':[],'unnamed':[]}).encode())).decode()
    uploading=True;send_catalog_batch(tr,previous,state,records,details,audit)
   else:uploading=True;tr.call('checkpoint',state=state)
   print(json.dumps({'phase':'store_catalog','offset':start,'next_offset':next_start,'total_matching':total,'games':len(records),'complete':done}),flush=True)
   if done:break
  except Exception as error:
   state.clear();state.update(previous)
   if uploading:raise
   state['transport_failures']+=1;state.update(last_error='Store catalog page retained for retry: '+type(error).__name__,heartbeat=int(time.time()))
   tr.call('checkpoint',state=state)
   print('::warning::Store catalog page retained for retry: '+type(error).__name__,flush=True);time.sleep(3)
 return state

def main():
 ap=argparse.ArgumentParser();ap.add_argument('--seconds',type=int,default=21600);ap.add_argument('--owners-seconds',type=int,default=300);ap.add_argument('--engine-seconds',type=int,default=60);ap.add_argument('--enrich-only',action='store_true');ap.add_argument('--skip-release-refresh',action='store_true');ap.add_argument('--batch',type=int,default=1000);ap.add_argument('--local');ap.add_argument('--scan-to',type=int,default=MAX_APP_ID);args=ap.parse_args()
 if not 1<=args.batch<=5000 or not 1<=args.scan_to<=MAX_APP_ID or not 1<=args.seconds<=21600 or args.enrich_only and args.local or not 0<=args.owners_seconds<=600 or not 0<=args.engine_seconds<=120:raise ValueError('Invalid scan bounds or ownership budget')
 tr=Transport(os.environ.get('STEAM_SYNC_URL','https://syzoz.com/chart/steam-sync.php'),os.environ.get('STEAM_SYNC_TOKEN',''),args.local)
 if not args.local and len(tr.token)<32:raise ValueError('Missing Steam upload credential')
 state=initial()|tr.call('state');state.update(status='starting',heartbeat=int(time.time()),run_id=os.environ.get('GITHUB_RUN_ID','local')+'-'+os.environ.get('GITHUB_RUN_ATTEMPT','1'));tr.call('begin',state=state)
 client=None;started=time.monotonic();error=None;owner_budget=0 if args.local else min(args.owners_seconds,max(0,args.seconds-1));owner_remaining=owner_budget
 try:
  if not args.local and not args.skip_release_refresh:
   from steam_releases import refresh
   refresh(tr,started+args.seconds-owner_budget-30)
  if owner_budget:
   before=time.monotonic();budget=owner_budget if args.enrich_only else owner_budget/2
   summary=owner_phase(tr,state,min(started+args.seconds,before+budget),args.engine_seconds if args.enrich_only else args.engine_seconds/2);owner_remaining=max(0,owner_budget-(time.monotonic()-before));print(json.dumps(dict(phase='owners',**summary)),flush=True)
  if args.enrich_only:
   state.update(status='checkpointed',phase='Enrichment checkpoint saved',heartbeat=int(time.time()));tr.call('finish',state=state);return
  catalog_deadline=started+args.seconds-owner_remaining
  if not args.local:
   scan_store_catalog(tr,state,catalog_deadline)
   if owner_remaining:owner_phase(tr,state,min(started+args.seconds,time.monotonic()+owner_remaining),args.engine_seconds/2)
   state.update(status='checkpointed',phase='Public Store catalog checkpoint saved',heartbeat=int(time.time()));tr.call('finish',state=state)
   return
  client=SteamClient()
  with Timeout(60,RuntimeError('Steam anonymous login timed out')):
   if client.anonymous_login()!=EResult.OK:raise RuntimeError('Anonymous login rejected')
  if not state['change_number']:state['change_number']=client.get_changes_since(0,app_changes=True,package_changes=False).current_change_number
  # Snapshot all changes before advancing the persisted change cursor.
  if not state['pending_changes']:
   changes=client.get_changes_since(state['change_number'],app_changes=True,package_changes=False)
   if getattr(changes,'force_full_app_update',False) or getattr(changes,'force_full_update',False):
    state['cursor']=1;state['scan_pass']+=1;state['change_number']=changes.current_change_number;state['rescan_reason']='Steam change history expired; rebuilding accessible catalog'
   else:state['pending_changes']=sorted({c.appid for c in changes.app_changes});state['change_target']=changes.current_change_number
  retry_snapshot=list(state['failed_batches']);state['failed_batches']=list(retry_snapshot)
  while time.monotonic()<catalog_deadline:
   remaining=catalog_deadline-time.monotonic()
   if remaining<=1:break
   previous=json.loads(json.dumps(state))
   retry=False
   if state['pending_changes']:ids=state['pending_changes'][:args.batch];kind='changes'
   elif retry_snapshot:
    ids=retry_snapshot.pop(0);state['failed_batches'].remove(ids);kind='retry';retry=True
   else:
    if state['change_target']:state['change_number']=state['change_target'];state['change_target']=0
    if state['cursor']>args.scan_to:break
    ids=list(range(state['cursor'],min(args.scan_to,state['cursor']+args.batch-1)+1));kind='scan'
   state.update(status='running',phase=kind,heartbeat=int(time.time()),batch_from=min(ids),batch_to=max(ids))
   uploading=False
   try:
    with Timeout(min(65,remaining),RuntimeError('PICS batch timed out')):info=client.get_product_info(apps=ids)
    if not isinstance(info,dict) or 'apps' not in info:raise RuntimeError('Incomplete PICS response')
    apps=info.get('apps') or {};records=[r for i,a in apps.items() if (r:=normalize(i,a))];details=store_dates(records,deadline=catalog_deadline,include_details=True)
    fetch_engines(records,catalog_deadline)
    returned={int(i) for i in apps};unknown=[i for i in ids if i not in returned];unnamed=[int(i) for i,a in apps.items() if not (a.get('common') or {}).get('name')]
    if kind=='scan':state['cursor']=max(ids)+1;state['scanned_ids']+=len(ids);state['unknown_ids']+=len(unknown);state['restricted_records']+=len(unnamed)
    elif kind=='changes':state['pending_changes']=state['pending_changes'][len(ids):]
    # Unknown/restricted outcomes are audit data, never successful catalog records.
    audit=base64.b64encode(gzip.compress(json.dumps({'unknown':unknown,'unnamed':unnamed}).encode())).decode()
    state['heartbeat']=int(time.time());uploading=True;send_catalog_batch(tr,previous,state,records,details,audit)
    print(json.dumps({'phase':kind,'from':min(ids),'to':max(ids),'named':len(records),'games':sum(r['type']=='game' for r in records),'unknown':len(unknown),'unnamed':len(unnamed),'next_id':state['cursor']}),flush=True)
   except Exception as e:
    state=previous
    if uploading and not isinstance(e,BatchDataError):raise
    # Retry data failures on a later run. Smaller groups isolate bad records.
    if retry:state['failed_batches'].remove(ids)
    middle=len(ids)//2
    groups=[ids[:middle],ids[middle:]] if middle and isinstance(e,BatchDataError) else [ids]
    state['failed_batches'].extend(groups)
    state['transport_failures']+=1;state['last_error']=str(e)
    print(f'::warning::Steam {kind} batch {min(ids)}-{max(ids)} queued for retry: {type(e).__name__}: {e}',flush=True)
    if kind=='scan':state['cursor']=max(ids)+1
    elif kind=='changes':state['pending_changes']=state['pending_changes'][len(ids):]
    tr.call('checkpoint',state=state);time.sleep(3)
   time.sleep(1)
  if owner_remaining:
   summary=owner_phase(tr,state,min(started+args.seconds,time.monotonic()+owner_remaining),args.engine_seconds/2);print(json.dumps(dict(phase='owners',**summary)),flush=True)
  state.update(status='checkpointed',phase='Waiting for next run',heartbeat=int(time.time()));tr.call('finish',state=state)
 except CheckpointUnavailable:
  raise
 except BaseException as e:
  error=e;state.update(status='failed',last_error=type(e).__name__+': '+str(e),heartbeat=int(time.time()));
  try:tr.call('finish',state=state)
  except Exception:pass
 finally:
  if client is not None:client.logout()
 if error:raise error
if __name__=='__main__':
 try:main()
 except CheckpointUnavailable as error:
  print(f'::warning::{error}. Skipping unavailable work; saved checkpoints remain pending for a later sync.',flush=True)
