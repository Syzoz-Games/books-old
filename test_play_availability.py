import io,json,time,unittest,tempfile,os,sqlite3
from unittest.mock import patch
from urllib.request import Request
from catalog_pipeline import play_availability as a
from catalog_pipeline.worker import fetch_play
from test_play_database_contract import fixture,response,PACKAGE

def absent():return json.dumps([['wrb.fr','Ws7gDc',None,None,None,[5],PACKAGE]]).encode()
class AvailabilityTests(unittest.TestCase):
 def run_case(self, replies):
  def get(req,timeout):
   region=req.full_url.split('gl=')[1].split('&')[0]
   value=replies[region]
   if isinstance(value,Exception):raise value
   return io.BytesIO(value)
  with patch.object(a,'REGIONS',('US','GB','IN')),patch('catalog_pipeline.worker.urlopen',side_effect=get):
   return fetch_play([PACKAGE])
 def test_primary_rate_limit_is_retried_not_amplified_across_countries(self):
  from urllib.error import HTTPError
  for status in (429,503):
   error=HTTPError('https://play.google.com',status,'temporary',{},None)
   with patch('catalog_pipeline.worker.urlopen',side_effect=error) as fetch:
    with self.assertRaises(HTTPError):fetch_play([PACKAGE])
   self.assertEqual(fetch.call_count,1)
 def test_all_absent_requires_every_market(self):
  rows,errors=self.run_case(dict.fromkeys(('US','GB','IN'),absent()))
  self.assertFalse(errors);self.assertEqual(rows[PACKAGE]['availability'],'removed')
  self.assertEqual(set(rows[PACKAGE]['country_availability']['markets']),{'US','GB','IN'})
 def test_foreign_live_rescues_listing_and_counts(self):
  rows,errors=self.run_case({'US':absent(),'GB':response(fixture())})
  self.assertFalse(errors);self.assertEqual(rows[PACKAGE]['storefront'],'GB')
  self.assertIn('install_count',rows[PACKAGE]['play']);self.assertNotIn('release_ts',rows[PACKAGE]['play'])
 def test_error_never_counts_as_absence(self):
  for failed in (OSError('timeout'),b'garbage',b'[]'):
   rows,errors=self.run_case({'US':absent(),'GB':failed,'IN':absent()})
   self.assertFalse(rows);self.assertEqual(errors[PACKAGE]['code'],'play_country_unconfirmed')
 def test_primary_transport_failure_can_recover_elsewhere(self):
  rows,errors=self.run_case({'US':OSError('timeout'),'GB':response(fixture())})
  self.assertFalse(errors);self.assertEqual(rows[PACKAGE]['storefront'],'GB')
 def test_primary_transport_error_never_authorizes_removal(self):
  rows,errors=self.run_case({'US':OSError('timeout'),'GB':absent(),'IN':absent()})
  self.assertFalse(rows);self.assertIn(PACKAGE,errors)
 def test_us_success_does_not_request_other_markets(self):
  rows,errors=self.run_case({'US':response(fixture())})
  self.assertIn(PACKAGE,rows);self.assertFalse(errors)
 def test_exhausted_budget_never_removes(self):
  now=int(time.time());rows,errors=a.resolve([PACKAGE],{PACKAGE:{'availability':'removed','checked_at':now}}, {},0,'url',None,Request)
  self.assertFalse(rows);self.assertEqual(errors[PACKAGE]['code'],'play_country_unconfirmed')

 def test_checkpoint_reuses_only_recent_absence(self):
  old=os.getcwd()
  with tempfile.TemporaryDirectory() as folder:
   try:
    os.chdir(folder);sqlite3.connect('collection.sqlite').close()
    rows,errors=self.run_case({'US':absent(),'GB':absent(),'IN':OSError('timeout')})
    self.assertFalse(rows)
    # GB must be reused; no response supplied for it on the resumed attempt.
    rows,errors=self.run_case({'US':absent(),'IN':absent()})
    self.assertEqual(rows[PACKAGE]['availability'],'removed')
   finally:os.chdir(old)
