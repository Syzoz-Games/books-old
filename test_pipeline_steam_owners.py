import unittest
import io
from unittest.mock import patch
from catalog_pipeline.steam_owners import parse_page,SteamOwners
from catalog_pipeline.worker import PendingWork
class OwnersTests(unittest.TestCase):
 def test_cached_database_error_changes_only_next_reserved_request(self):
  from catalog_pipeline.steam_owners import OwnerPageFetcher,CachedOwnerResponse
  class Response(io.BytesIO):
   def __init__(self,body,cached):super().__init__(body);self.headers={'CF-Cache-Status':cached}
  fetch=OwnerPageFetcher()
  with patch('catalog_pipeline.steam_owners.urlopen',side_effect=[Response(b'Connection failed: Too many connections','STALE'),Response(b'{}','HIT')]) as open_url:
   with self.assertRaises(CachedOwnerResponse):fetch(3)
   self.assertEqual(open_url.call_count,1)
   self.assertEqual(fetch(3),{})
  self.assertEqual([c.args[0].full_url for c in open_url.call_args_list],['https://steamspy.com/api.php?request=all&page=3','https://steamspy.com/api.php?page=3&request=all'])
 def test_uncached_or_unrecognized_error_does_not_change_cache_key(self):
  from catalog_pipeline.steam_owners import OwnerPageFetcher
  for body,cache in [(b'Connection failed: Too many connections','MISS'),(b'Unexpected upstream reply','STALE')]:
   response=io.BytesIO(body);response.headers={'CF-Cache-Status':cache}
   fetch=OwnerPageFetcher()
   with patch('catalog_pipeline.steam_owners.urlopen',return_value=response):
    with self.assertRaises(ValueError):fetch(3)
   self.assertFalse(fetch.alternate)
 def test_http_rate_limit_does_not_change_cache_key(self):
  from urllib.error import HTTPError
  from catalog_pipeline.steam_owners import OwnerPageFetcher
  fetch=OwnerPageFetcher()
  with patch('catalog_pipeline.steam_owners.urlopen',side_effect=HTTPError('https://steamspy.com',429,'rate limit',{},None)):
   with self.assertRaises(HTTPError):fetch(3)
  self.assertFalse(fetch.alternate)
 def test_estimates_only_never_overwrite_primary_ratings(self):
  result=parse_page({'10':{'appid':10,'owners':'0 .. 20,000','positive':100,'negative':10}},100)
  row=result['records'][0]
  self.assertEqual(row['installs'],0);self.assertEqual(row['installs_max'],20000)
  self.assertNotIn('rating',row);self.assertNotIn('rating_count',row)
 def test_missing_is_audited_not_zero(self):
  result=parse_page({'10':{'appid':10,'owners':None}},100)
  self.assertEqual(result['records'],[]);self.assertEqual(result['invalid_appids'],[10])
 def test_identity_mismatch_not_applied(self):
  self.assertEqual(parse_page({'10':{'appid':20,'owners':'1 .. 2'}},100)['invalid_appids'],[10])
 def test_retry_obtains_new_reservation(self):
  calls=[];clock=[0];fetches=[0];cursor=[0]
  def rpc(request,timeout):
   calls.append(request['action'])
   if request['action']=='owners-state':return {'state':'pending','next_page':cursor[0]}
   if request['action']=='owners-reserve':return {'state':'reserved','checked_at':100+len(calls)}
   p=request['payload'];cursor[0]=p['page']+1
   return {'state':'done' if p['source_rows']==0 else 'pending','next_page':cursor[0],'known_rows':len(p['records']),'unknown_rows':0,'invalid_rows':0}
  def fetch(page,timeout):
   fetches[0]+=1
   if fetches[0]==1:raise OSError('temporary')
   return {'10':{'appid':10,'owners':'1 .. 2'}} if page==0 else {}
  result=SteamOwners(1,rpc,fetch=fetch,clock=lambda:clock[0]).run(200)
  self.assertEqual(result['state'],'done');self.assertEqual(calls.count('owners-reserve'),4)
 def test_cached_day_skips_source(self):
  result=SteamOwners(1,lambda *a:{'state':'done','source_cycle':2},fetch=lambda *a: self.fail('unexpected fetch')).run(10**20)
  self.assertEqual(result['source_cycle'],2)
 def test_empty_first_page_not_complete(self):
  def rpc(request,timeout):return {'state':'pending','next_page':0} if request['action']=='owners-state' else {'state':'reserved','checked_at':100}
  with self.assertRaises(PendingWork):SteamOwners(1,rpc,fetch=lambda *a,**k:{}).run(10**20)
 def test_empty_final_page_requires_second_read(self):
  counts={'fetch':0,'submit':0}
  def rpc(request,timeout):
   if request['action']=='owners-state':return {'state':'pending','next_page':1}
   if request['action']=='owners-reserve':return {'state':'reserved','checked_at':100}
   counts['submit']+=1;return {'state':'done','next_page':2,'known_rows':0,'unknown_rows':0,'invalid_rows':0}
  def fetch(*a,**k):counts['fetch']+=1;return {}
  SteamOwners(1,rpc,fetch=fetch).run(10**20)
  self.assertEqual(counts,{'fetch':2,'submit':1})
 def test_alias_identity_cannot_duplicate_a_row(self):
  with self.assertRaisesRegex(ValueError,'Duplicate'):
   parse_page({'10':{'appid':10,'owners':'1 .. 2'},'010':{'appid':10,'owners':'1 .. 2'}},100)
 def test_deadline_boundary_does_not_spin_with_zero_sleep(self):
  with self.assertRaises(PendingWork):
   SteamOwners(1,lambda *a:{'state':'pending','next_page':0},clock=lambda:135,sleep=lambda n:self.fail('zero sleep loop')).run(200)
 def test_failure_breaks_empty_confirmation_sequence(self):
  fetches=[0]
  def rpc(request,timeout):
   if request['action']=='owners-state':return {'state':'pending','next_page':1}
   if request['action']=='owners-reserve':return {'state':'reserved','checked_at':100}
   return {'state':'done','next_page':2,'known_rows':0,'unknown_rows':0,'invalid_rows':0}
  def fetch(*a,**kw):
   fetches[0]+=1
   if fetches[0]==2:raise OSError('temporary')
   return {}
  SteamOwners(1,rpc,fetch=fetch).run(10**20)
  self.assertEqual(fetches[0],4)
 def test_all_invalid_page_does_not_advance(self):
  def rpc(request,timeout):
   if request['action']=='owners-state':return {'state':'pending','next_page':3}
   if request['action']=='owners-reserve':return {'state':'reserved','checked_at':100}
   self.fail('Unverified page submitted')
  with self.assertRaises(PendingWork):
   SteamOwners(1,rpc,fetch=lambda *a,**kw:{'10':{'appid':10,'owners':None}}).run(10**20)
if __name__=='__main__':unittest.main()
