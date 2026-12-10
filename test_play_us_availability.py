import io,json,unittest
from unittest.mock import patch
from urllib.error import HTTPError
from catalog_pipeline.worker import fetch_play
from test_play_database_contract import fixture,response,PACKAGE

class USAvailabilityTests(unittest.TestCase):
 def absent(self):return json.dumps([['wrb.fr','Ws7gDc',None,None,None,[5],PACKAGE]]).encode()
 def test_verified_us_absence_removes_saved_game_with_us_evidence(self):
  with patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(self.absent())) as network:
   rows,errors=fetch_play([PACKAGE])
  self.assertEqual(network.call_count,1);self.assertFalse(errors)
  self.assertEqual(rows[PACKAGE]['availability'],'removed')
  evidence=rows[PACKAGE]['country_availability']
  self.assertEqual(evidence['scope'],'US');self.assertEqual(set(evidence['markets']),{'US'})
 def test_absent_discovery_identity_is_excluded(self):
  with patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(self.absent())) as network:
   rows,errors=fetch_play([PACKAGE],discovery=True)
  self.assertEqual(network.call_count,1);self.assertEqual(rows[PACKAGE]['availability'],'excluded')
 def test_errors_do_not_create_removal_or_fallback_requests(self):
  for error in [OSError('timeout'),HTTPError('',429,'limited',{},None)]:
   with patch('catalog_pipeline.worker.urlopen',side_effect=error) as network:
    with self.assertRaises(OSError):fetch_play([PACKAGE])
   self.assertEqual(network.call_count,1)
 def test_live_us_metrics_have_no_fallback(self):
  with patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(response(fixture()))) as network:
   rows,errors=fetch_play([PACKAGE])
  self.assertEqual(network.call_count,1);self.assertIn('play',rows[PACKAGE]);self.assertFalse(errors)
 def test_malformed_response_never_proves_removal(self):
  with patch('catalog_pipeline.worker.urlopen',return_value=io.BytesIO(b'[]')):
   rows,errors=fetch_play([PACKAGE])
  self.assertFalse(rows);self.assertIn(PACKAGE,errors)
