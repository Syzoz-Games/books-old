"""One resumable SteamSpy bulk stream per Steam stage, with host-wide rate reservations."""
import json
import time
from urllib.request import Request, urlopen
from .steam_fields import owner_fields
from .worker import Worker, PendingWork, BudgetExhausted

FIELDS = ('appid','installs','installs_max','installs_estimated','installs_source','installs_checked_at')


class CachedOwnerResponse(OSError):
    """SteamSpy's CDN cached a successful HTTP response containing an error."""


def parse_page(raw, checked_at):
    if raw == []:
        raw = {}
    if not isinstance(raw, dict) or len(raw)>1000:
        raise ValueError('Invalid ownership page')
    rows, invalid, seen = [], [], set()
    for identity, item in raw.items():
        if not isinstance(identity,str) or not identity.isascii() or not identity.isdecimal() or not 1<=int(identity)<=2**32-1:
            raise ValueError('Invalid ownership identity')
        appid=int(identity)
        if appid in seen:
            raise ValueError("Duplicate ownership identity")
        seen.add(appid)
        try:
            record=owner_fields(appid,item,checked_at)
            rows.append({key:record[key] for key in FIELDS})
        except (ValueError, TypeError, OverflowError):
            invalid.append(appid)
    return {'records':rows,'invalid_appids':invalid,'source_rows':len(raw),'checked_at':checked_at}


def fetch_page(page, timeout=30, *, alternate=False):
    query=('page='+str(page)+'&request=all') if alternate else ('request=all&page='+str(page))
    request=Request('https://steamspy.com/api.php?'+query,headers={'User-Agent':'SyzozCatalog/2.0'})
    with urlopen(request, timeout=timeout) as response:
        raw=response.read(4_000_001)
        cached=response.headers.get('CF-Cache-Status','').upper() in ('HIT','STALE','UPDATING','REVALIDATED')
    if len(raw)>4_000_000:raise ValueError('Ownership page exceeds size bound')
    if cached and raw.strip()==b'Connection failed: Too many connections':
        raise CachedOwnerResponse('SteamSpy cached a database connection error')
    return json.loads(raw)


class OwnerPageFetcher:
    def __init__(self):self.alternate=False
    def __call__(self,page,timeout=30):
        try:return fetch_page(page,timeout,alternate=self.alternate)
        except CachedOwnerResponse:
            # Only two equivalent canonical query forms, no random cache keys
            # and no immediate extra request. The next attempt still obtains
            # the host's global one-per-minute reservation before fetching.
            self.alternate=not self.alternate
            raise


class SteamOwners:
    def __init__(self,cycle,rpc,fetch=fetch_page,clock=time.monotonic,sleep=time.sleep):
        self.cycle=cycle;self.worker=Worker(cycle,rpc,clock=clock,sleep=sleep);self.fetch=OwnerPageFetcher() if fetch is fetch_page else fetch
    def call(self,action,deadline,**fields):
        return self.worker.request({'schema':2,'cycle':self.cycle,'provider':'steam','action':action,**fields},min(deadline,self.worker.clock()+90))
    def run(self,deadline):
        state=self.call('owners-state',deadline)
        empty_page=None
        source_failure=False
        while state['state']!='done':
            if self.worker.clock()>=deadline-65:
                error = PendingWork if source_failure else BudgetExhausted
                raise error('Ownership lane checkpointed before deadline')
            page=int(state['next_page'])
            permit=self.call('owners-reserve',deadline,page=page)
            if permit['state']=='done':return permit
            if permit['state']=='wait':
                seconds=permit.get('seconds')
                if type(seconds) is not int or not 1<=seconds<=60:raise ValueError('Invalid ownership reservation wait')
                self.worker.sleep(min(seconds,max(0,deadline-self.worker.clock()-65)));continue
            if permit['state']!='reserved' or type(permit.get('checked_at')) is not int:raise ValueError('Invalid source reservation')
            # Every network retry obtains a new host reservation; never burst after HTTP429/timeouts.
            try:payload=parse_page(self.fetch(page,timeout=30),permit['checked_at'])
            except (OSError,ValueError) as error:
                source_failure=True
                print(json.dumps({'phase':'owners_retry','page':page,'error':type(error).__name__}),flush=True)
                empty_page=None
                state=self.call('owners-state',deadline);continue
            source_failure=False
            if payload['source_rows']>0 and not payload['records']:
                raise PendingWork('Ownership page contains no verified estimates; saved cursor retained')
            if payload['source_rows']>0:
                empty_page=None
            if page==0 and payload['source_rows']==0:raise PendingWork('Empty first ownership page is not a complete source')
            if payload['source_rows']==0 and empty_page!=page:
                empty_page=page
                continue
            payload['page']=page
            state=self.call('owners-submit',deadline,payload=payload)
            if state.get('next_page')!=page+1 or state.get('state') not in ('pending','done'):
                raise ValueError('Invalid ownership receipt')
            if state['state']=='done' and payload['source_rows']!=0:
                raise ValueError('Source completion requires an empty end page')
            if state['state']=='pending' and payload['source_rows']==0:raise ValueError('Invalid ownership receipt')
            print(json.dumps({'phase':'owners','page':page,'state':state['state'],
                              'known':state['known_rows'],'unknown':state['unknown_rows'],
                              'unavailable':state['invalid_rows']}),flush=True)
        return state
