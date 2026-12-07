"""Exercise the actual PHP entry point with isolated auth/database fixtures."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest


class ReceiverTest(unittest.TestCase):
    def test_batch_dispatch_and_rejection(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / 'private.json').write_text(json.dumps({'upload_token': 'x'*64}))
            for name in ('checkpoint-batch.php', 'checkpoint-routing.php', 'checkpoint-slots.php'):
                (root / name).write_text((Path('host') / name).read_text())
            (root / 'pipeline-protocol.php').write_text('''<?php
function pipeline_authorize_run($r,$bind){if($r['dispatch_token']!=='valid')throw new InvalidArgumentException();}
function pipeline_authenticated_request($r){pipeline_authorize_run($r,false);return ['action'=>$r['action']];}
''')
            source = Path('host/ssh-receiver.php').read_text()
            source = source.replace('/home/syzondmr/steam-catalog/private.json', str(root/'private.json'))
            source = source.replace('/home/syzondmr/catalog-migration', tmp)
            script = root/'receiver.php'
            script.write_text(source)
            base = dict(schema=2, provider='google_play', cycle=53)
            request = dict(base, action='checkpoint-batch', github={'run_id':'1'}, dispatch_token='valid', requests=[dict(base, action='discovery-known', packages=['com.example.game'])])
            def run():
                return subprocess.run(['php',str(script)],input=json.dumps({'token':'x'*64,'request':request}),text=True,capture_output=True,env=dict(os.environ,SSH_ORIGINAL_COMMAND='catalog-database-v2'))
            result=run()
            self.assertEqual(result.returncode,0,result.stderr)
            self.assertEqual(json.loads(result.stdout)['results'][0]['reply']['action'],'discovery-known')
            request['dispatch_token']='invalid'
            self.assertEqual(run().returncode,2)
            request['dispatch_token']='valid'
            request['requests'][0]['cycle']=54
            self.assertEqual(run().returncode,2)

if __name__=='__main__': unittest.main()
