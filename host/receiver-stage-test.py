"""Host-only isolated receiver probe; credentials never leave the host or enter argv."""
import json
import os
from pathlib import Path
import subprocess

root = Path('/home/syzondmr/catalog-pipeline-stage')
source = (root / 'ssh-receiver.php').read_text()
# Test the candidate dependency tree without changing the installed forced command.
source = source.replace('/home/syzondmr/catalog-migration/pipeline-protocol.php', str(root / 'pipeline-protocol.php'))
target = root / 'ssh-receiver-staged-test.php'
target.write_text(source)
target.chmod(0o600)
token = json.loads(Path('/home/syzondmr/steam-catalog/private.json').read_text())['upload_token']

def call(command, request, credential=token):
    env = dict(os.environ, SSH_ORIGINAL_COMMAND=command)
    result = subprocess.run(['/usr/local/bin/php', str(target)],
                            input=json.dumps({'token': credential, 'request': request}).encode(),
                            stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=env, timeout=20)
    return result.returncode, json.loads(result.stdout)

try:
    code, result = call('catalog-database-v2', {'action': 'transport-health'})
    assert code == 0 and result['protocol'] == 'catalog-database-v2' and result['paused'] is True
    assert call('catalog-database-v2', {'action': 'transport-health'}, 'invalid')[0] == 2
    assert call('sh', {'action': 'transport-health'})[0] == 2
    assert call('steam-catalog-v1', {'action': 'collect'})[0] == 2
    assert call('catalog-database-v2', {'schema': 2, 'cycle': 1, 'provider': 'google_play', 'action': 'start'})[0] == 2
    code, result = call('catalog-database-v2', {'schema': 2, 'cycle': 1, 'provider': 'google_play', 'action': 'claim'})
    assert code == 2  # Claims without a host-bound run are rejected even while paused.
    for malformed in (None, [], 'not an envelope'):
        result = subprocess.run(['/usr/local/bin/php', str(target)], input=json.dumps(malformed).encode(), stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=dict(os.environ, SSH_ORIGINAL_COMMAND='catalog-database-v2'), timeout=20)
        assert result.returncode == 2 and json.loads(result.stdout).get('error') == 'Catalog request rejected'
    print(json.dumps({'ok': True, 'authentication': True, 'command_restriction': True,
                      'legacy_writes_rejected': True, 'controller_actions_rejected': True, 'paused': True}))
finally:
    target.unlink(missing_ok=True)
