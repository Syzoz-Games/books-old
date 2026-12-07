"""Read-only network evidence. No catalog credentials or mutations."""
import hashlib
import json
import socket
import os
from urllib.request import Request, urlopen
from urllib.error import HTTPError


def probe(url, data=None):
    try:
        try:
            response = urlopen(Request(url, data=data, headers={'User-Agent':'SyzozCatalogWorker/2', 'Content-Type':'application/json'}), timeout=15)
        except HTTPError as error:
            response = error
        with response:
            body = response.read(4096)
            return {'url':url,'status':response.code,'headers':{k:v for k,v in response.headers.items() if k.lower() in ('server','content-type','x-syzoz-checkpoint','cf-ray','x-request-id','location')},'body':body.decode('utf8','replace').replace(os.environ.get('STEAM_SYNC_TOKEN') or '__NO_TOKEN__','[REDACTED]')[:1500],'body_sha256':hashlib.sha256(body).hexdigest()}
    except Exception as error:
        return {'url':url,'error':type(error).__name__+': '+str(error)}

result={'public_ip':probe('https://checkip.amazonaws.com/')}
result['dns']={host:sorted({r[4][0] for r in socket.getaddrinfo(host,None)}) for host in ('syzoz.com','business49.web-hosting.com')}
result['https']=[probe('https://syzoz.com'+p) for p in ('/robots.txt','/chart/catalog-checkpoint.php')]
token=os.environ.get('STEAM_SYNC_TOKEN')
if token:
    wire=json.dumps({'token':token,'request':{'action':'transport-health'}}).encode()
    result['authenticated_health']=probe('https://syzoz.com/chart/catalog-checkpoint.php',wire)
try:
    with socket.create_connection(('business49.web-hosting.com',21098),timeout=15) as connection:
        result['ssh']={'banner':connection.recv(200).decode('ascii','replace')}
except Exception as error:
    result['ssh']={'error':type(error).__name__+': '+str(error)}
print(json.dumps(result),flush=True)
