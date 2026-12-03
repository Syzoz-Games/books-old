"""Shared Steam parsing, independent of networking and collector state."""
import re
import time
import unicodedata
import urllib.parse
from datetime import datetime, timezone
MAX_APP_ID = 2**32 - 1

def timestamp(v):
 try:n=int(v);return n if 0<n<MAX_APP_ID else None
 except (ValueError,TypeError):return None

def public_update(data):
 result={'updated_date':None,'updated_source':None};depots=data.get('depots')
 if not isinstance(depots,dict):return result
 branches=depots.get('branches')
 if not isinstance(branches,dict) or not isinstance(branches.get('public'),dict):return result
 public=branches['public'];key='timebuildupdated' if 'timebuildupdated' in public else 'timeupdated';value=public.get(key)
 if type(value) is not int and not (isinstance(value,str) and value.isascii() and value.isdecimal()):return result
 try:seconds=int(value)
 except ValueError:return result
 if not 1063324800<=seconds<=int(time.time())+300:return result
 return {'updated_date':datetime.fromtimestamp(seconds,timezone.utc).isoformat().replace('+00:00','Z'),'updated_source':'steam_public_build' if key=='timebuildupdated' else 'steam_public_branch'}

def public_size(data):
 # One shared download-byte field: public Windows64/English, no optional DLC
 # or shared-app redistributables. Installed bytes/cloud quota are not sizes.
 unknown={'size':None};depots=data.get('depots')
 if not isinstance(depots,dict):return unknown
 total=0;found=False
 for depotid,depot in depots.items():
  if not (isinstance(depotid,str) and depotid.isascii() and depotid.isdecimal()):continue
  if not isinstance(depot,dict):return unknown
  config=depot.get('config') or {}
  if not isinstance(config,dict):return unknown
  if any(value not in (None,'',0,'0',False) for value in (depot.get('dlcappid'),config.get('optionaldlc'),depot.get('sharedinstall'),depot.get('depotfromapp'))):continue
  oslist=config.get('oslist') or '';language=config.get('language') or '';arch=config.get('osarch') or ''
  if not isinstance(oslist,str) or not isinstance(language,str) or type(arch) not in (str,int):return unknown
  if oslist.strip() and 'windows' not in oslist.lower().replace(',',' ').split():continue
  if language.strip().lower() not in ('','english') or str(arch).strip() not in ('','64'):continue
  manifests=depot.get('manifests') or {}
  if not isinstance(manifests,dict):return unknown
  if 'public' not in manifests:continue
  manifest=manifests['public']
  if not isinstance(manifest,dict):return unknown
  value=manifest.get('download')
  if type(value) is not int and not (isinstance(value,str) and value.isascii() and value.isdecimal()):return unknown
  try:size=int(value)
  except ValueError:return unknown
  if not 0<=size<=9007199254740991 or total+size>9007199254740991:return unknown
  total+=size;found=True
 return {'size':total if found else None}

def normalize(appid,data):
 c=data.get('common') or {};name=c.get('name');kind=str(c.get('type','unknown')).lower()
 if not name:return None
 associations=c.get('associations') or {};developers=[x.get('name','') for x in associations.values() if isinstance(x,dict) and x.get('type')=='developer'] if isinstance(associations,dict) else []
 icon=''
 for field,ext,lengths in [('clienticon','ico',(32,40)),('icon','jpg',(40,))]:
  image_hash=c.get(field)
  if isinstance(image_hash,str) and len(image_hash) in lengths and all(x in '0123456789abcdef' for x in image_hash.lower()):
   icon='https://cdn.akamai.steamstatic.com/steamcommunity/public/images/apps/'+str(appid)+'/'+image_hash.lower()+'.'+ext;break
 version=None;depots=data.get('depots');branches=depots.get('branches') if isinstance(depots,dict) else None;public=branches.get('public') if isinstance(branches,dict) else None;build=public.get('buildid') if isinstance(public,dict) else None
 if (type(build) is int or isinstance(build,str) and 1<=len(build)<=16 and build.isascii() and build.isdecimal()) and 0<int(build)<=9007199254740991:version='Build '+str(int(build))
 return {'appid':int(appid),'name':str(name)[:500],'type':kind,'release_ts':timestamp(c.get('steam_release_date')),'original_release_ts':None,'coming_soon':c.get('releasestate')=='prerelease','windows':'windows' in str(c.get('oslist','')).lower(),'developer':', '.join(developers)[:500],'icon':icon,'restricted':bool(data.get('_missing_token',False)),'is_free':None,'installs':None,'installs_max':None,'installs_estimated':None,'installs_source':None,'installs_checked_at':None,'rating':None,'rating_count':None,'rating_source':None,'rating_checked_at':None,'category':None,'tags':None,'version':version,'description':None,'price':None,'ads_supported':None,'iap':None,'architectures':None,**public_update(data),**public_size(data)}

def parse_store_tags(document):
 response=document.get('response') if isinstance(document,dict) else None;tags=response.get('tags') if isinstance(response,dict) else None
 if not isinstance(tags,list) or len(tags)>10000:raise ValueError('Invalid tag dictionary')
 names={}
 for row in tags:
  if not isinstance(row,dict):raise ValueError('Invalid tag dictionary entry')
  tagid=row.get('tagid');name=row.get('name')
  if type(tagid) is not int or not 1<=tagid<=MAX_APP_ID or not isinstance(name,str) or not 1<=len(name.strip())<=80 or any(unicodedata.category(c).startswith('C') for c in name):raise ValueError('Invalid tag dictionary identity')
  if tagid in names and names[tagid]!=name.strip():raise ValueError('Conflicting tag names')
  names[tagid]=name.strip()
 return names

def store_json_fields(item,names,checked_at):
 out={};reviews=item.get('reviews') if isinstance(item.get('reviews'),dict) else {};summary=reviews.get('summary_filtered')
 if isinstance(summary,dict):
  count=summary.get('review_count');percent=summary.get('percent_positive')
  if type(count) is int and 0<count<=9007199254740991 and type(percent) is int and 0<=percent<=100:out.update(rating=5*percent/100,rating_count=count,rating_source='steam_store_summary',rating_checked_at=checked_at)
 ids=item.get('tagids')
 if not isinstance(ids,list) or not ids:
  tags=item.get('tags');ids=[row.get('tagid') for row in tags if isinstance(row,dict)] if isinstance(tags,list) else []
 labels=[];seen=set()
 for tagid in ids:
  label=names.get(tagid) if type(tagid) is int else None
  if isinstance(label,str) and label.casefold() not in seen:labels.append(label);seen.add(label.casefold())
  if len(labels)==20:break
 if labels:out.update(category=labels[0],tags=labels)
 return out

def bbcode_text(value):
 if not isinstance(value,str):return ''
 value=re.sub(r'\[(?:img|video|previewyoutube)(?:=[^\]]*)?\].*?\[/(?:img|video|previewyoutube)\]','',value,flags=re.I|re.S)
 value=re.sub(r'\[/?(?:h[1-6]|p|list|olist|quote)(?:=[^\]]*)?\]','\n',value,flags=re.I).replace('[*]','\n• ')
 value=re.sub(r'\[/?[a-z][a-z0-9_]*(?:=[^\]]*)?\]','',value,flags=re.I)
 return re.sub(r'\n[ \t]*\n(?:[ \t]*\n)+','\n\n',value).strip()

def store_asset(path):
 if not isinstance(path,str) or not path.startswith('steam/apps/') or '://' in path or '..' in path:return None
 return 'https://shared.fastly.steamstatic.com/store_item_assets/'+path

def store_detail_json(record,item,checked_at):
 appid=record['appid'];basic=item.get('basic_info') if isinstance(item.get('basic_info'),dict) else {};release=item.get('release') if isinstance(item.get('release'),dict) else {};assets=item.get('assets') if isinstance(item.get('assets'),dict) else {}
 screenshots=item.get('screenshots') if isinstance(item.get('screenshots'),dict) else {};shots=[]
 for row in screenshots.get('all_ages_screenshots',[])+screenshots.get('mature_content_screenshots',[]):
  filename=row.get('filename') if isinstance(row,dict) else None
  if isinstance(filename,str) and filename.startswith('steam/apps/'+str(appid)+'/') and (url:=store_asset(filename)) and url not in shots:shots.append(url)
 trailer_data=item.get('trailers') if isinstance(item.get('trailers'),dict) else {};trailers=[]
 for kind in ('highlights','other_trailers'):
  for row in trailer_data.get(kind,[]):
   if not isinstance(row,dict):continue
   trailer={'id':row.get('trailer_id'),'name':row.get('trailer_name'),'highlight':kind=='highlights'};fmt=row.get('trailer_url_format','');query=urllib.parse.urlsplit(fmt).query if isinstance(fmt,str) else ''
   thumb=row.get('screenshot_medium') or row.get('screenshot_full')
   if isinstance(fmt,str) and isinstance(thumb,str):trailer['thumbnail']=store_asset(fmt.replace('${FILENAME}',thumb))
   for video in row.get('adaptive_trailers',[]):
    path=video.get('cdn_path') if isinstance(video,dict) else None;encoding=video.get('encoding') if isinstance(video,dict) else None
    if encoding in ('hls_h264','dash_h264','dash_av1') and isinstance(path,str) and path.startswith(str(appid)+'/') and '..' not in path and '://' not in path:trailer[encoding]='https://video.akamai.steamstatic.com/store_trailers/'+path+('?' +query if query else '')
   if any(key in trailer for key in ('hls_h264','dash_h264','dash_av1')):trailers.append(trailer)
 summary=(item.get('reviews') or {}).get('summary_filtered',{}) if isinstance(item.get('reviews'),dict) else {};platforms=item.get('platforms') if isinstance(item.get('platforms'),dict) else {};fmt=assets.get('asset_url_format');header=assets.get('header')
 label=release.get('custom_release_date_message') or release.get('coming_soon_display')
 if not label and record.get('release_ts'):label=datetime.fromtimestamp(record['release_ts'],timezone.utc).strftime('%b %d, %Y')
 return {'schema':1,'appid':appid,'is_free':record.get('is_free'),'short_description':basic.get('short_description'),'description':bbcode_text(item.get('full_description_bbcode')) or record.get('description') or '', 'genres':[],'categories':['In-App Purchases'] if record.get('iap') is True else [],'screenshots':shots,'trailers':trailers,'release_label':label,'release_ts':record.get('release_ts'),'original_release_ts':record.get('original_release_ts'),'checked_at':checked_at,'platforms':{target:platforms[source] for source,target in [('windows','windows'),('mac','mac'),('steamos_linux','linux')] if type(platforms.get(source)) is bool},'publishers':[row['name'] for row in basic.get('publishers',[]) if isinstance(row,dict) and isinstance(row.get('name'),str)],'developers':[row['name'] for row in basic.get('developers',[]) if isinstance(row,dict) and isinstance(row.get('name'),str)],'country':'US','store_url':'https://store.steampowered.com/app/'+str(appid)+'/','source':'Steam Store JSON','header_image':store_asset(fmt.replace('${FILENAME}',header)) if isinstance(fmt,str) and isinstance(header,str) else None,'reviews':{key:summary.get(key) for key in ('review_count','percent_positive','review_score','review_score_label')}}

def owner_fields(appid,data,checked_at):
 # Shared installs field deliberately carries the LOWER owner estimate, never
 # an exact download count, a midpoint, concurrent players, or a revenue proxy.
 if not isinstance(data,dict) or type(data.get('appid')) is not int or data['appid']!=appid or data.get('success') is False:raise ValueError('Unavailable ownership response')
 owners=data.get('owners');number=r'(?:0|[1-9][0-9]*|[1-9][0-9]{0,2}(?:,[0-9]{3})+)'
 match=re.fullmatch(r'\s*('+number+r')\s*\.\.\s*('+number+r')\s*',owners) if isinstance(owners,str) else None
 if not match:raise ValueError('Invalid ownership range')
 low,high=(int(value.replace(',','')) for value in match.groups())
 if not 0<=low<=high<=9007199254740991:raise ValueError('Invalid ownership bounds')
 if type(checked_at) is not int or not 1<=checked_at<=9007199254740991:raise ValueError('Invalid ownership observation time')
 record={'appid':appid,'installs':low,'installs_max':high,'installs_estimated':True,'installs_source':'steamspy','installs_checked_at':checked_at}
 positive=data.get('positive');negative=data.get('negative')
 # A missing/malformed review response must not discard a valid owner estimate.
 if type(positive) is int and type(negative) is int and 0<=positive<=9007199254740991 and 0<=negative<=9007199254740991 and 0<positive+negative<=9007199254740991:
  record.update(rating=5*positive/(positive+negative),rating_count=positive+negative,rating_source='steamspy_reviews',rating_checked_at=checked_at)
 tags=data.get('tags');ranked=[]
 if isinstance(tags,dict) and tags:
  for name,votes in tags.items():
   if not isinstance(name,str) or not 1<=len(name.strip())<=80 or any(unicodedata.category(c).startswith('C') for c in name) or type(votes) is not int or not 0<=votes<=9007199254740991:
    ranked=[];break
   ranked.append((name.strip(),votes))
 if ranked:
  ranked.sort(key=lambda item:(-item[1],item[0].casefold(),item[0]));names=[];seen=set()
  for name,votes in ranked:
   if name.casefold() not in seen:names.append(name);seen.add(name.casefold())
   if len(names)==20:break
  record.update(category=names[0],tags=names)
 return record

def review_fields(appid,data,checked_at):
 # The public review summary is global across the requested all-language scope.
 if type(appid) is not int or not 1<=appid<=MAX_APP_ID or type(checked_at) is not int or not 1<=checked_at<=9007199254740991:raise ValueError('Invalid review identity or timestamp')
 if not isinstance(data,dict) or type(data.get('success')) is not int or data['success']!=1 or not isinstance(data.get('query_summary'),dict):raise ValueError('Unavailable Steam review summary')
 summary=data['query_summary'];positive=summary.get('total_positive');negative=summary.get('total_negative');total=summary.get('total_reviews')
 if any(type(n) is not int or not 0<=n<=9007199254740991 for n in (positive,negative,total)) or positive+negative!=total:raise ValueError('Invalid Steam review counts')
 if total==0:return {}
 return {'rating':5*positive/total,'rating_count':total,'rating_source':'steam_reviews','rating_checked_at':checked_at}
