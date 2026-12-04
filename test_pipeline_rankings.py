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
    def test_changed_list_recheck_is_paced(self):
        import steam_rankings as rankings
        clock=[100.0];reads=[]
        def fetch(name,start,deadline):
            reads.append(clock[0])
            return {'name':name,'start':start,'total':250,'rows':[{'key':str(i),'appid':str(i+1)} for i in range(start,min(start+100,250))]}
        def sleep(seconds):clock[0]+=seconds
        with patch.object(rankings,'fetch',side_effect=fetch),patch.object(rankings.time,'monotonic',side_effect=lambda:clock[0]),patch.object(rankings.time,'sleep',side_effect=sleep),patch('builtins.print'):
            total,pages=rankings.verified_pages('popularwishlistfile',{'rows':[]},{},200)
        self.assertEqual(total,250)
        self.assertEqual(set(pages),{0,100,200})
        self.assertEqual(reads,[100,101,102,103])
    def test_last_changed_list_can_use_remaining_finalizer_budget(self):
        import tempfile,json,hashlib
        from pathlib import Path
        import steam_rankings as rankings
        clock=[100.0];names=list(rankings.SOURCES);deadlines=[]
        def verify(name,first,staged,deadline):
            duration=240 if name==names[-1] else 5
            deadlines.append(deadline)
            if clock[0]+duration>=deadline:raise rankings.RankingValidationTimeout('recheck needs more than 180 seconds')
            clock[0]+=duration
            return 1,staged
        with tempfile.TemporaryDirectory() as folder:
            folder=Path(folder)
            first={name:{'name':name,'start':0,'total':1,'rows':[{'key':'app/10','appid':'10'}]} for name in names}
            manifest={'tasks':[[name,0] for name in names],'totals':{name:1 for name in names},'first':first,'run_id':'fixture','attempt':1,'started':1,'region':'US'}
            (folder/'plan.json').write_text(json.dumps(manifest));digest=hashlib.sha256((folder/'plan.json').read_bytes()).hexdigest()
            for slot in range(60):
                (folder/f'worker-{slot}.json').write_text(json.dumps({'slot':slot,'plan':digest,'pages':[first[name] for name,start in manifest['tasks'][slot::60]]}))
            with patch.object(rankings,'verified_pages',side_effect=verify),patch.object(rankings.time,'monotonic',side_effect=lambda:clock[0]),patch('builtins.print'):
                result=rankings.assemble(folder,deadline=700)
        self.assertEqual(set(result['files']),set(names));self.assertEqual(result['skipped'],{})
        self.assertEqual(deadlines[-1],700);self.assertEqual(clock[0],350)
    def fixture(self):
        return {'files': {name: {'10': 1, '20': 3} for name in SOURCES},
                'totals': {name: 3 for name in SOURCES}, 'finished': 1800000000, 'skipped': {}}
    def test_alias_and_unknown_platform_keep_audited_position_gaps(self):
        for evidence in [{'evidence':'steam_identity_alias','success':1,'appid':10,'canonical_appid':20,'store_url_path':'app/20/Canonical'}, {'evidence':'steam_platform_unavailable','success':1,'appid':10,'windows':None}]:
            snapshots=database_snapshots(self.fixture(),{'steam:10':evidence})
            self.assertEqual(snapshots[0]['entries'],[{'package':'steam:20','position':3}])
            self.assertEqual(snapshots[0]['excluded'][0]['position'],1)
            bad={**evidence,'success':False}
            with self.assertRaises(ValueError):database_snapshots(self.fixture(),{'steam:10':bad})
        with self.assertRaises(ValueError):database_snapshots(self.fixture(),{'steam:10':{'evidence':'steam_identity_alias','success':1,'appid':10,'canonical_appid':20,'store_url_path':'app/10/Wrong'}})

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
