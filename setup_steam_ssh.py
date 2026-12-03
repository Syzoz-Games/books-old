"""Configure the existing catalog-only key without exposing it to process arguments."""
import os
from pathlib import Path
import tempfile

HOST_KEY='[business49.web-hosting.com]:21098 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIP38POQHHqXzkj9aHS8Sx2YXZ1e7o3iPpdrQnFew7N1A'

def main():
    key=os.environ.get('STEAM_SYNC_SSH_KEY','')
    if not key.strip():raise RuntimeError('Missing restricted Steam SSH key')
    folder=Path(tempfile.mkdtemp(prefix='steam-ssh.',dir=os.environ['RUNNER_TEMP']))
    for name,content in [('key',key.rstrip()+'\n'),('known_hosts',HOST_KEY+'\n')]:
        fd=os.open(folder/name,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
        with os.fdopen(fd,'w') as out:out.write(content)
    with open(os.environ['GITHUB_ENV'],'a') as out:
        out.write('STEAM_SSH_KEY_FILE='+str(folder/'key')+'\n')
        out.write('STEAM_SSH_KNOWN_HOSTS_FILE='+str(folder/'known_hosts')+'\n')
        # A private, per-job socket reuses authentication for bounded RPCs.
        # OpenSSH expires the idle master after one minute.
        out.write('STEAM_SSH_CONTROL_PATH='+str(folder/'control')+'\n')
    print('Configured pinned, catalog-only SSH transport')
if __name__=='__main__':main()
