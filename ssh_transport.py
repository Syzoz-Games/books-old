"""Authenticated catalog requests through a pinned, forced-command SSH key."""
import json,os,subprocess

def enabled():
    return bool(os.environ.get('STEAM_SSH_KEY_FILE'))

def close():
    """Close this job's idle master; request authentication stays per channel."""
    control=os.environ.get('STEAM_SSH_CONTROL_PATH')
    if not control:return
    try:
        subprocess.run(['ssh','-S',control,'-O','exit','-p','21098',
                        'syzondmr@business49.web-hosting.com'],
                       stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,timeout=10)
    except (OSError,subprocess.TimeoutExpired):
        pass  # ControlPersist still expires the private socket after 60 seconds.

def request(data,token,timeout,protocol="steam-catalog-v1"):
    if protocol not in ("steam-catalog-v1", "catalog-database-v2"):
        raise ValueError("Unsupported catalog SSH protocol")
    key=os.environ['STEAM_SSH_KEY_FILE'];known=os.environ['STEAM_SSH_KNOWN_HOSTS_FILE']
    command=['ssh','-T','-p','21098','-i',key,'-o','BatchMode=yes','-o','IdentitiesOnly=yes',
             '-o','StrictHostKeyChecking=yes','-o','UserKnownHostsFile='+known,
             '-o','ConnectTimeout=15','-o','ServerAliveInterval=10','-o','ServerAliveCountMax=2',
             ]
    control=os.environ.get('STEAM_SSH_CONTROL_PATH')
    if control:
        command.extend(['-o','ControlMaster=auto','-o','ControlPersist=60','-o','ControlPath='+control])
    command.extend(['syzondmr@business49.web-hosting.com',protocol])
    wire=json.dumps({'token':token,'request':data},ensure_ascii=False,separators=(',',':'),allow_nan=False).encode()
    try:result=subprocess.run(command,input=wire,stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=timeout)
    except subprocess.TimeoutExpired:raise OSError('SSH checkpoint timed out') from None
    if result.returncode==2:raise RuntimeError('Catalog checkpoint rejected the request')
    if result.returncode:
        # Classify known diagnostics without exposing stderr, host paths or keys.
        stderr=result.stderr.lower()
        reason=next((label for needle,label in (
            (b'connection timed out','connection_timeout'),
            (b'operation timed out','connection_timeout'),
            (b'permission denied','authentication_failed'),
            (b'host key verification failed','host_key_mismatch'),
            (b'connection refused','connection_refused'),
            (b'could not resolve hostname','dns_failed'),
            (b'connection reset','connection_reset'),
            (b'no route to host','unreachable'),
        ) if needle in stderr),'unclassified')
        raise OSError('SSH checkpoint unavailable (exit %d; %s)'%(result.returncode,reason))
    try:reply=json.loads(result.stdout)
    except (ValueError,UnicodeError):raise OSError('SSH checkpoint returned invalid JSON') from None
    if not isinstance(reply,dict) or 'error' in reply:raise RuntimeError('Catalog checkpoint returned an application error')
    return reply
