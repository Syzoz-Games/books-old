import ast,http.client,json,os,random,subprocess,time,unittest,urllib.request,urllib.error
from pathlib import Path
from unittest.mock import patch
import ssh_transport
class TransportTests(unittest.TestCase):
 def setUp(self):
  self.env=patch.dict(os.environ,{'STEAM_SSH_KEY_FILE':'/key','STEAM_SSH_KNOWN_HOSTS_FILE':'/pinned'});self.env.start()
 def tearDown(self):self.env.stop()
 def test_payload_and_pinned_command(self):
  with patch('subprocess.run',return_value=subprocess.CompletedProcess([],0,b'{"saved":1}',b'')) as run:
   self.assertEqual(ssh_transport.request({'action':'ratings'},'secret',25),{'saved':1})
   args,kw=run.call_args;self.assertIn('StrictHostKeyChecking=yes',args[0]);self.assertIn('UserKnownHostsFile=/pinned',args[0]);self.assertNotIn('secret',str(args));self.assertEqual(json.loads(kw['input'])['token'],'secret');self.assertNotIn('shell',kw)
 def test_error_classification_never_exposes_stderr(self):
  for raw,label in [(b'host secret: Connection timed out','connection_timeout'),(b'Permission denied secret','authentication_failed')]:
   with patch('subprocess.run',return_value=subprocess.CompletedProcess([],255,b'',raw)),self.assertRaises(OSError) as caught:ssh_transport.request({},'secret',25)
   self.assertIn(label,str(caught.exception));self.assertNotIn('secret',str(caught.exception))
 def test_errors(self):
  for rc,error in [(2,RuntimeError),(75,OSError),(255,OSError)]:
   with patch('subprocess.run',return_value=subprocess.CompletedProcess([],rc,b'',b'secret')),self.assertRaises(error) as caught:ssh_transport.request({},'secret',25)
   self.assertNotIn('secret',str(caught.exception))
 def test_private_job_connection_reuse_preserves_request_auth(self):
  with patch.dict(os.environ,{'STEAM_SSH_CONTROL_PATH':'/private-job/control'}),patch('subprocess.run',return_value=subprocess.CompletedProcess([],0,b'{"saved":1}',b'')) as run:
   for number in range(2):ssh_transport.request({'batch':number},'secret',25,protocol='catalog-database-v2')
   for number,call in enumerate(run.call_args_list):
    command=call.args[0]
    self.assertIn('ControlMaster=auto',command);self.assertIn('ControlPersist=60',command)
    self.assertIn('ControlPath=/private-job/control',command)
    self.assertIn('StrictHostKeyChecking=yes',command)
    self.assertEqual(command[-1],'catalog-database-v2')
    self.assertEqual(json.loads(call.kwargs['input']),{'token':'secret','request':{'batch':number}})
 def test_bad_reply(self):
  for body,error in [(b'<html>',OSError),(b'[]',RuntimeError),(b'{"error":"secret"}',RuntimeError)]:
   with patch('subprocess.run',return_value=subprocess.CompletedProcess([],0,body,b'')),self.assertRaises(error):ssh_transport.request({},'secret',25)
 def test_existing_transport_routes_ssh_without_http(self):
  tree=ast.parse(Path('collect.py').read_text());nodes=[x for x in tree.body if isinstance(x,(ast.ClassDef,ast.FunctionDef)) and x.name in ('Transport','BatchDataError','CheckpointUnavailable','NoRedirect','wire_json')]
  scope=dict(Path=Path,json=json,time=time,random=random,urllib=__import__('urllib'),http=__import__('http'),ssh_transport=ssh_transport)
  exec(compile(ast.Module(body=nodes,type_ignores=[]),'collect.py','exec'),scope)
  with patch('ssh_transport.request',return_value={'records':[]}) as call,patch('urllib.request.build_opener',side_effect=AssertionError('HTTP used')):
   self.assertEqual(scope['Transport']('https://example.invalid','secret').call('release-candidates',limit=50),{'records':[]});self.assertEqual(call.call_args.args[0],{'action':'release-candidates','limit':50})
if __name__=='__main__':unittest.main()
