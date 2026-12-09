import io,json,time,sqlite3,unittest,os,tempfile
from urllib.error import HTTPError
from urllib.request import Request
from unittest.mock import patch
from catalog_pipeline import play_availability as a
from test_play_database_contract import PACKAGE,fixture,response

def absent():return json.dumps([['wrb.fr','Ws7gDc',None,None,None,[5],PACKAGE]]).encode()

class AvailabilityReviewTests(unittest.TestCase):
 def resolve(self,initial,replies,discovery=False):
  self.calls=[]
  def get(req,timeout):
   region=req.full_url.split('gl=')[1].split('&')[0];self.calls.append(region)
   value=replies[region]
   if isinstance(value,Exception):raise value
   return io.BytesIO(value)
  with patch.object(a,'REGIONS',('US','GB','IN')),patch.object(a,'_cache',return_value={}):
   return a.resolve([PACKAGE],initial,{},time.monotonic()+10,'https://example.com/?gl=US',get,Request,discovery=discovery)
 def test_partial_us_preserved_with_foreign_install_time(self):
  raw=fixture();raw[1][2][13]=None
  initial,_=a.parse_response(response(raw),[PACKAGE],100)
  data=fixture();data[1][2][51]=[[None,1],None,[None,2]]
  result,errors=self.resolve(initial,{'GB':response(data)})
  row=result[PACKAGE]
  self.assertEqual(row['play']['rating'],4.5)
  self.assertEqual(row['play']['install_count'],123)
  self.assertEqual(row['play']['checked_at'],100)
  self.assertEqual(row['install_storefront'],'GB')
  self.assertGreater(row['install_checked_at'],100)
  self.assertFalse(errors)
 def test_discovery_non_game_stays_excluded(self):
  data=fixture();data[1][2][79]=[[['Tools',None,'TOOLS']]]
  initial={PACKAGE:{'availability':'removed','checked_at':int(time.time())}}
  result,errors=self.resolve(initial,{'GB':response(data)},True)
  self.assertEqual(result[PACKAGE]['availability'],'excluded');self.assertFalse(errors)
 def test_rate_limit_stops_scanning(self):
  initial={PACKAGE:{'availability':'removed','checked_at':int(time.time())}}
  result,errors=self.resolve(initial,{'GB':HTTPError('url',429,'throttle',{},None)})
  self.assertFalse(result);self.assertEqual(self.calls,['GB'])
  self.assertEqual(errors[PACKAGE]['code'],'play_country_unconfirmed')
 def test_sqlite_failure_is_optional_cache_miss(self):
  with patch.object(a.Path,'is_file',return_value=True),patch.object(a.sqlite3,'connect',side_effect=sqlite3.OperationalError('locked')):
   self.assertEqual(a._cache('load',(PACKAGE,)),{})

 def test_first_live_without_installs_continues_to_next_region(self):
  data=fixture();data[1][2][13]=None
  initial={PACKAGE:{'availability':'removed','checked_at':int(time.time())}}
  result,errors=self.resolve(initial,{'GB':response(data),'IN':response(fixture())})
  self.assertEqual(self.calls,['GB','IN'])
  self.assertEqual(result[PACKAGE]['storefront'],'GB')
  self.assertEqual(result[PACKAGE]['install_storefront'],'IN')
  self.assertEqual(result[PACKAGE]['play']['install_count'],123)
  self.assertFalse(errors)
 def test_seed_is_validated_and_survives_local_resume(self):
  now=int(time.time());prior=os.getcwd()
  with tempfile.TemporaryDirectory() as directory:
   try:
    os.chdir(directory)
    db=sqlite3.connect('collection.sqlite');db.close()
    valid={'schema':1,'package':PACKAGE,'version':a.DATA['source_version'],'markets':{
      'GB':{'state':'not_found','checked_at':now-60},
      'IN':{'state':'not_found','checked_at':now-a.EVIDENCE_TTL-1},
      'US':{'state':'not_found','checked_at':now-60}}}
    a.seed_checks([{'package':PACKAGE,'country_availability':valid}])
    self.assertEqual(a._cache('load',(PACKAGE,)),{PACKAGE:{'GB':now-60}})
    a._cache('load',(),clears=(PACKAGE,))
    self.assertEqual(a._cache('load',(PACKAGE,)),{})
   finally:os.chdir(prior)
