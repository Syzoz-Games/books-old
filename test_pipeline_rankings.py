import copy
import unittest
from unittest.mock import patch
import time
from catalog_pipeline.steam_discovery import SteamDiscovery
from catalog_pipeline.worker import PendingWork
from catalog_pipeline.rankings import database_snapshots
from steam_rankings import SOURCES


class RankingsTests(unittest.TestCase):
    def test_rate_limit_survives_work_slice_boundary(self):
        import io
        from urllib.error import HTTPError
        import steam_rankings as rankings
        clock=[100.0];attempts=[]
        def fetch(*args,**kwargs):
            attempts.append(clock[0])
            if len(attempts)==1:
                raise HTTPError('https://store.steampowered.com/search/results/',429,'throttled',{'Retry-After':'120'},None)
            return io.BytesIO(b'{"success":1}')
        def sleep(seconds):clock[0]+=seconds
        with patch.dict(rankings._SOURCE_RETRY_AT,{},clear=True),patch.object(rankings,'urlopen',side_effect=fetch),patch.object(rankings.time,'monotonic',side_effect=lambda:clock[0]),patch.object(rankings.time,'sleep',side_effect=sleep),patch.object(rankings.random,'random',return_value=0),patch('builtins.print'):
            with self.assertRaises(rankings.RankingValidationTimeout):rankings.request('https://store.steampowered.com/search/results/',deadline=110)
            clock[0]=105
            with self.assertRaises(rankings.RankingValidationTimeout):rankings.request('https://store.steampowered.com/search/results/',deadline=200)
            self.assertEqual(attempts,[100])
            self.assertEqual(rankings.request('https://store.steampowered.com/search/results/',deadline=300),{'success':1})
            self.assertEqual(attempts,[100,220])
    def test_source_cooldown_does_not_delay_host_publication(self):
        import io
        import steam_rankings as rankings
        with patch.dict(rankings._SOURCE_RETRY_AT,{'store.steampowered.com':1000},clear=True),patch.object(rankings.time,'monotonic',return_value=100),patch.object(rankings.time,'sleep') as sleep,patch.object(rankings,'urlopen',return_value=io.BytesIO(b'{"status":"published"}')):
            self.assertEqual(rankings.request('https://syzoz.com/chart/steam-rankings-sync.php',deadline=200),{'status':'published'})
            sleep.assert_not_called()
    def fixture(self):
        return {'files': {name: {'10': 1, '20': 3} for name in SOURCES},
                'totals': {name: 3 for name in SOURCES}, 'finished': 1800000000, 'skipped': {}}
    def test_preserves_source_positions(self):
        snapshots = database_snapshots(self.fixture())
        self.assertEqual(len(snapshots), 3)
        self.assertEqual([r['position'] for r in snapshots[0]['entries']], [1, 3])
    def test_explicit_exclusion_keeps_position_gap(self):
        snapshots = database_snapshots(self.fixture(), {'steam:10': {'appid': 10, 'success': 1, 'type': 1, 'evidence': 'steam_store_ineligible'}})
        self.assertEqual(snapshots[0]['expected_rows'], 1)
        self.assertEqual(snapshots[0]['entries'][0]['position'], 3)
        self.assertEqual(snapshots[0]['source_app_rows'], 2)
    def test_unavailable_unknown_rank_is_audited_not_called_removed(self):
        snapshots=database_snapshots(self.fixture(), {'steam:10':{'evidence':'steam_listing_unavailable','appid':10,'success':2}})
        self.assertEqual(snapshots[0]['excluded'][0]['evidence'],'steam_listing_unavailable')
        self.assertEqual(snapshots[0]['entries'][0]['position'],3)
    def test_incomplete_collection_not_published(self):
        result = self.fixture();result['skipped'] = {next(iter(SOURCES)): 'timeout'}
        with self.assertRaises(ValueError):database_snapshots(result)
    def test_duplicate_position_rejected(self):
        result = self.fixture();result['files'][next(iter(SOURCES))]['20'] = 1
        with self.assertRaises(ValueError):database_snapshots(result)
    def test_unknown_ranked_app_is_explicitly_resolved(self):
        resolver = SteamDiscovery(1, lambda *a: None)
        with patch('catalog_pipeline.steam_discovery.fetch_items', return_value={20: {'appid':20,'success':1,'type':1}}):
            rows, details, excluded, at = resolver.resolve(['steam:10','steam:20'], ['steam:10'], time.monotonic()+60)
        self.assertEqual(rows, {})
        self.assertEqual(excluded['steam:20']['evidence'], 'steam_store_ineligible')
    def test_unknown_response_is_not_a_removal(self):
        resolver = SteamDiscovery(1, lambda *a: None, sleep=lambda _:None)
        with patch('catalog_pipeline.steam_discovery.fetch_items', return_value={20: {'appid':20,'success':2}}):
            rows, details, excluded, _ = resolver.resolve(['steam:20'], [], time.monotonic()+60)
        self.assertEqual(rows, {})
        self.assertEqual(excluded['steam:20'], {'appid':20,'success':2,'evidence':'steam_listing_unavailable'})
    def test_missing_list_rejected(self):
        result = self.fixture();del result['files'][next(iter(SOURCES))]
        with self.assertRaises(ValueError):database_snapshots(result)


if __name__ == '__main__':unittest.main()
