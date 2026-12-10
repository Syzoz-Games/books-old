import io, unittest
from urllib.error import HTTPError
from catalog_pipeline.play_transport import PlayGate

class PlayTransportTests(unittest.TestCase):
 def setUp(self):
  self.now=0.;self.sleeps=[]
  def sleep(delay):self.sleeps.append(delay);self.now+=delay
  self.gate=PlayGate(2,.125,clock=lambda:self.now,sleep=sleep)
 def test_rate_limit_retries_after_shared_retry_after(self):
  calls=[]
  def opener(request,timeout):
   calls.append(self.now)
   if len(calls)==1:raise HTTPError('https://play.google.com',429,'limited',{'Retry-After':'45'},io.BytesIO())
   return io.BytesIO(b'ok')
  with self.gate.open(opener,None,90) as response:self.assertEqual(response.read(),b'ok')
  self.assertEqual(calls,[0,45]);self.assertEqual(self.sleeps,[45])
 def test_other_lane_observes_cooldown(self):
  self.gate.throttle(HTTPError('',429,'',{},None))
  self.gate.wait(60)
  self.assertEqual(self.now,30)
 def test_budget_exhausted_does_not_send_another_request(self):
  calls=[]
  def opener(request,timeout):
   calls.append(1);raise HTTPError('',429,'',{'Retry-After':'120'},None)
  with self.assertRaises(HTTPError):
   with self.gate.open(opener,None,30):pass
  self.assertEqual(len(calls),1)
  with self.assertRaises(TimeoutError):self.gate.wait(90)
 def test_non_transient_error_not_retried(self):
  calls=[]
  def opener(request,timeout):calls.append(1);raise HTTPError('',404,'',{},None)
  with self.assertRaises(HTTPError):
   with self.gate.open(opener,None,30):pass
  self.assertEqual(len(calls),1)
 def test_capacity_released_after_read_error(self):
  for _ in range(3):
   with self.assertRaises(ValueError):
    with self.gate.open(lambda *a,**k:io.BytesIO(b'ok'),None,30):raise ValueError('bad data')
 def test_successful_requests_are_paced(self):
  self.gate.wait(10);self.gate.wait(10)
  self.assertEqual(self.now,.125)
if __name__=='__main__':unittest.main()
