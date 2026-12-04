"""Manual bounded capacity probe: same pinned SSH transport, rollback-only writes."""
import concurrent.futures as cf
import json, os, subprocess, time, statistics, random
from pathlib import Path
from urllib.request import urlopen, Request, HTTPRedirectHandler, build_opener
from urllib.error import HTTPError

TOKEN=os.environ['STEAM_SYNC_TOKEN']
NONCE=os.environ['PROBE_NONCE']
ROOT=Path(os.environ['RUNNER_TEMP'])
MODE=os.environ.get('PROBE_MODE','writes')
TRANSPORT=os.environ.get('PROBE_TRANSPORT','ssh')
if MODE == 'queued':
    from catalog_queue_load import main
    main()
    raise SystemExit(0)

def command(slot):
    return ['ssh','-T','-p','21098','-i',os.environ['STEAM_SSH_KEY_FILE'],
            '-o','BatchMode=yes','-o','IdentitiesOnly=yes','-o','StrictHostKeyChecking=yes',
            '-o','UserKnownHostsFile='+os.environ['STEAM_SSH_KNOWN_HOSTS_FILE'],
            '-o','ConnectTimeout=10','-o','ServerAliveInterval=5','-o','ServerAliveCountMax=2',
            '-o','ControlMaster=auto','-o','ControlPersist=20','-o','ControlPath='+str(ROOT/('probe-'+str(slot))),
            'syzondmr@business49.web-hosting.com','catalog-database-v2']

def ssh_call(slot):
    started=time.monotonic()
    data={'token':TOKEN,'request':{'action':'transport-health'} if MODE=='health' else {'action':'transport-load-probe','nonce':NONCE,'slot':slot}}
    try:
        r=subprocess.run(command(slot),input=json.dumps(data).encode(),capture_output=True,timeout=20)
        # Report fixed error categories only; never raw stderr/request credentials.
        error=next((name for marker,name in [(b'fork:','host_fork_limit'),(b'Resource temporarily unavailable','host_resource_limit'),(b'Connection refused','connection_refused'),(b'Connection reset','connection_reset'),(b'kex_exchange_identification','ssh_handshake_failed')] if marker in r.stderr),None)
        try:reply=json.loads(r.stdout)
        except ValueError:reply={}
        return {'slot':slot,'ok':r.returncode==0 and (reply.get('protocol')=='catalog-database-v2' if MODE=='health' else reply.get('rolled_back') is True and reply.get('records') == 50),'seconds':round(time.monotonic()-started,3),'exit':r.returncode,'error':error or reply.get('probe_error'),'db_code':reply.get('db_code'),'db_seconds':reply.get('seconds'),'rows':reply.get('records')}
    except subprocess.TimeoutExpired:return {'slot':slot,'ok':False,'seconds':20,'error':'client_timeout'}
    finally:
        try:subprocess.run(['ssh','-S',str(ROOT/('probe-'+str(slot))),'-O','exit','-p','21098','syzondmr@business49.web-hosting.com'],capture_output=True,timeout=5)
        except subprocess.TimeoutExpired:pass

class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self,*args):return None

def http_call(slot):
    started=time.monotonic();busy=0;attempts=0;db_seconds=0;busy_codes={};network_errors=0
    payload={'token':TOKEN,'request':{'action':'transport-health'} if MODE=='health' else {'action':'transport-load-probe','nonce':NONCE,'slot':slot}}
    wire=json.dumps(payload).encode()
    while time.monotonic()-started<90:
        attempts+=1
        try:
            req=Request('https://syzoz.com/chart/catalog-checkpoint.php',data=wire,headers={'Content-Type':'application/json','User-Agent':'SyzozCatalogWorker/2'})
            with build_opener(NoRedirect()).open(req,timeout=15) as response:reply=json.loads(response.read(6004097))
            ok=reply.get('protocol')=='catalog-database-v2' if MODE=='health' else reply.get('rolled_back') is True and reply.get('records')==50
            return {'slot':slot,'ok':ok,'seconds':round(time.monotonic()-started,3),'attempts':attempts,'busy':busy,'busy_codes':busy_codes,'network_errors':network_errors,'db_seconds':reply.get('seconds'),'error':reply.get('probe_error'),'db_code':reply.get('db_code')}
        except HTTPError as e:
            code=e.code
            try:
                reason=json.loads(e.read(2048)).get('error','unknown')
            except (ValueError,OSError):reason='non_json'
            e.close()
            reason=reason if reason in ('Checkpoint busy','Catalog checkpoint unavailable','non_json') else 'unknown'
            busy_codes[reason]=busy_codes.get(reason,0)+1
            if code not in (429,503):return {'slot':slot,'ok':False,'error':'HTTP '+str(code),'attempts':attempts}
            busy+=1
        except (OSError,ValueError):busy+=1;network_errors+=1
        # Capacity contention should poll steadily, not leave long idle windows.
        time.sleep(min(random.uniform(2,4),max(0,90-(time.monotonic()-started))))
    return {'slot':slot,'ok':False,'error':'retry_budget','attempts':attempts,'busy':busy,'busy_codes':busy_codes,'network_errors':network_errors}

def call(slot):return http_call(slot) if TRANSPORT=='https' else ssh_call(slot)

def website():
    start=time.monotonic()
    try:
        with urlopen('https://syzoz.com/chart/',timeout=12) as r:r.read(256);return {'status':r.status,'seconds':round(time.monotonic()-start,3)}
    except Exception as e:return {'error':type(e).__name__,'seconds':round(time.monotonic()-start,3)}

reports=[]
levels=[int(x) for x in os.environ.get('PROBE_LEVELS','8,16,32,60').split(',')]
if not levels or any(x<1 or x>120 for x in levels):raise ValueError('Invalid probe levels')
for concurrency in levels:
    before=website();start=time.monotonic()
    with cf.ThreadPoolExecutor(max_workers=concurrency) as pool:
        futures=[pool.submit(call,i) for i in range(concurrency)]
        rows=[f.result() for f in futures]
    after=website()
    report={'transport':TRANSPORT,'mode':MODE,'concurrency':concurrency,'elapsed':round(time.monotonic()-start,3),'passed':sum(x['ok'] for x in rows),'website_before':before,'website_after':after,'requests':rows}
    reports.append(report);print(json.dumps(report),flush=True)
    Path('host-load-results.json').write_text(json.dumps(reports,indent=2))
    if any(not row['ok'] for row in rows) or 'error' in after:
        print('Stopped ramp after failed probe; production workflow unchanged.',flush=True)
        raise SystemExit(1)
    time.sleep(10)
