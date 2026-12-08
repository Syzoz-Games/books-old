import json
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from unittest.mock import patch
from catalog_pipeline import checkpoint_transport as transport

class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args): pass
    def do_POST(self):
        self.server.calls.append((self.path, self.rfile.read(int(self.headers['Content-Length']))))
        if self.path in ('/lease-lost','/unmarked-lease-lost','/other-conflict'):
            self.send_response(409);self.send_header('Content-Type','application/json')
            if self.path!='/unmarked-lease-lost':self.send_header('X-Syzoz-Checkpoint','2')
            self.end_headers()
            self.wfile.write(json.dumps({'error':'Checkpoint lease superseded' if self.path!='/other-conflict' else 'Other conflict'}).encode());return
        if self.path == '/redirect':
            self.send_response(307);self.send_header('Location', '/leak');self.end_headers();return
        status = 503 if self.path in ('/writer-busy','/application-unavailable') else 403 if self.path in ('/html-forbidden','/json-forbidden','/origin-forbidden','/legacy-forbidden') else int(self.path[1:]) if self.path[1:].isdigit() else 200
        self.send_response(status)
        if self.path in ('/html-forbidden','/html-challenge','/marked-html'):self.send_header('Content-Type','text/html')
        elif self.path in ('/json-forbidden','/origin-forbidden','/legacy-forbidden','/writer-busy','/application-unavailable'):self.send_header('Content-Type','application/json')
        if self.path=='/origin-forbidden':self.send_header('X-Syzoz-Checkpoint','2')
        if self.path=='/marked-html':self.send_header('X-Syzoz-Checkpoint','2')
        self.end_headers()
        if self.path in ('/html-challenge','/marked-html'):
            self.wfile.write(b'<html><title>One moment, please...</title>secret upstream</html>');return
        if self.path=='/legacy-forbidden':self.wfile.write(b'{"error":"Forbidden"}');return
        if self.path in ('/writer-busy','/application-unavailable'):
            self.wfile.write(json.dumps({'error':'Checkpoint busy' if self.path=='/writer-busy' else 'Catalog checkpoint unavailable'}).encode());return
        self.wfile.write(b'{"state":"committed","result":{"deferred_observations":1}}' if status==200 else b'secret upstream error')

class CheckpointTests(unittest.TestCase):
    def test_success_status_html_is_not_a_receipt(self):
        with patch.object(transport.ssh_transport,'enabled',return_value=False):
            with self.assertRaises(transport.CheckpointBusy) as caught:self.call('/html-challenge')
            self.assertNotIn('secret',str(caught.exception))
        with patch.object(transport.ssh_transport,'enabled',return_value=True), patch.object(transport.ssh_transport,'request',return_value={'bound':True}) as ssh:
            self.assertEqual(self.call('/html-challenge'),{'bound':True})
            ssh.assert_called_once_with({'batch':4},'private-token',3,protocol='catalog-database-v2')
            ssh.reset_mock()
            with self.assertRaises(OSError):self.call('/marked-html')
            ssh.assert_not_called()
            url='http://127.0.0.1:%d/html-challenge'%self.server.server_port
            with self.assertRaises(transport.CheckpointBusy):transport.request({'batch':4},'private-token',3,url=url)
            ssh.assert_not_called()
    def test_only_explicit_origin_lease_conflict_allows_recovery(self):
        with self.assertRaises(transport.CheckpointLeaseSuperseded):self.call('/lease-lost')
        for path in ('/unmarked-lease-lost','/other-conflict','/409'):
            with self.assertRaises(RuntimeError) as caught:self.call(path)
            self.assertNotIsInstance(caught.exception,transport.CheckpointLeaseSuperseded)
    def test_only_explicit_writer_admission_is_capacity_wait(self):
        with self.assertRaises(transport.CheckpointCapacityBusy):self.call('/writer-busy')
        for path in ('/application-unavailable','/503','/html-forbidden'):
            with self.assertRaises(transport.CheckpointBusy) as caught:self.call(path)
            self.assertNotIsInstance(caught.exception,transport.CheckpointCapacityBusy)
    @classmethod
    def setUpClass(cls):
        cls.server=ThreadingHTTPServer(('127.0.0.1',0),Handler);cls.server.calls=[]
        cls.thread=threading.Thread(target=cls.server.serve_forever,daemon=True);cls.thread.start()
    @classmethod
    def tearDownClass(cls): cls.server.shutdown();cls.server.server_close();cls.thread.join()
    def call(self,path):
        with patch.object(transport,'URL','http://127.0.0.1:%d%s'%(self.server.server_port,path)):
            return transport.request({'batch':4},'private-token',3)
    def test_checkpoint_falls_back_only_on_upstream_block(self):
        with patch.object(transport.ssh_transport,'enabled',return_value=True), patch.object(transport.ssh_transport,'request',return_value={'bound':True}) as ssh:
            with patch.object(transport,'URL','http://127.0.0.1:%d/html-forbidden'%self.server.server_port):
                result=transport.request({'action':'bind-run'},'private-token',3)
                self.assertEqual(result,{'bound':True})
                ssh.assert_called_once_with({'action':'bind-run'},'private-token',3,protocol='catalog-database-v2')
                self.assertEqual(transport.request({'action':'submit'},'private-token',3),{'bound':True})
            for path in ('/origin-forbidden','/legacy-forbidden'):
                with patch.object(transport,'URL','http://127.0.0.1:%d%s'%(self.server.server_port,path)):
                    with self.assertRaises(RuntimeError):transport.request({'action':'bind-run'},'private-token',3)
            self.assertEqual(ssh.call_count,2)

    def test_wire_and_receipt(self):
        self.assertEqual(self.call('/ok')['result']['deferred_observations'],1)
        path,body=self.server.calls[-1];self.assertNotIn('private-token',path)
        self.assertEqual(json.loads(body),{'token':'private-token','request':{'batch':4}})
    def test_capacity_retries_without_exposing_body(self):
        for status in (429,503):
            with self.assertRaises(transport.CheckpointBusy) as caught:self.call('/'+str(status))
            self.assertTrue(caught.exception.retry_jitter);self.assertNotIn('secret',str(caught.exception))
    def test_rejections_are_not_retried_as_overload(self):
        for status in (400,403,413,422):
            with self.assertRaises(RuntimeError):self.call('/'+str(status))
    def test_upstream_rejections_retry_but_origin_authentication_does_not(self):
        for path in ('/html-forbidden','/json-forbidden'):
            with self.assertRaises(transport.CheckpointBusy) as caught:self.call(path)
            self.assertNotIn('secret',str(caught.exception))
        for path in ('/origin-forbidden','/legacy-forbidden'):
            with self.assertRaises(RuntimeError):self.call(path)
    def test_redirect_cannot_forward_credential(self):
        before=len(self.server.calls)
        with self.assertRaises(RuntimeError):self.call('/redirect')
        self.assertEqual(len(self.server.calls),before+1)
        self.assertEqual(self.server.calls[-1][0],'/redirect')
    def test_payload_limit_before_network(self):
        before=len(self.server.calls)
        with self.assertRaises(ValueError):transport.request({'large':'x'*transport.MAX_BYTES},'private',3)
        self.assertEqual(len(self.server.calls),before)
if __name__=='__main__':unittest.main()
