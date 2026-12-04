"""Adapt verified Steam list positions to canonical database snapshots."""
from steam_rankings import SOURCES
from .steam import valid_identity_alias


def database_snapshots(result, excluded=None):
    excluded = excluded or {}
    files = result.get('files')
    if result.get('skipped') or not isinstance(files, dict) or set(files) != set(SOURCES):
        raise ValueError('All three ranking lists must validate before publication')
    at = result.get('finished')
    if type(at) is not int or at < 1:
        raise ValueError('Invalid ranking observation time')
    snapshots = []
    for name in SOURCES:
        ranks = files[name]
        if not isinstance(ranks, dict) or not ranks:
            raise ValueError('Empty ranking result')
        entries, positions, seen = [], set(), set()
        omitted = []
        for identity, position in ranks.items():
            if not isinstance(identity, (str, int)) or isinstance(identity, bool) or not str(identity).isascii() or not str(identity).isdecimal():
                raise ValueError('Invalid ranked AppID')
            appid = int(identity)
            if not 1 <= appid <= 2**32-1 or appid in seen or type(position) is not int or position < 1 or position in positions:
                raise ValueError('Duplicate or invalid ranking identity/position')
            seen.add(appid);positions.add(position)
            package = 'steam:' + str(appid)
            if package in excluded:
                evidence = excluded[package]
                unavailable = evidence.get('evidence')=='steam_listing_unavailable' and type(evidence.get('success')) is int and 0<=evidence['success']<=10000 and evidence['success']!=1
                ineligible = evidence.get('evidence')=='steam_store_ineligible' and evidence.get('success')==1 and ((type(evidence.get('type')) is int and evidence['type']!=0) or evidence.get('windows') is False)
                unnamed = evidence.get('evidence')=='steam_title_unavailable' and type(evidence.get('success')) is int and evidence['success']==1 and evidence.get('title')==''
                platform_unknown = evidence.get('evidence')=='steam_platform_unavailable' and type(evidence.get('success')) is int and evidence['success']==1 and 'windows' in evidence and evidence['windows'] is None
                alias = evidence.get('evidence')=='steam_identity_alias' and type(evidence.get('success')) is int and evidence['success']==1 and valid_identity_alias(appid,evidence.get('canonical_appid'),evidence.get('store_url_path'))
                if evidence.get('appid') != appid or not (unavailable or ineligible or unnamed or platform_unknown or alias):
                    raise ValueError('Invalid ranking exclusion')
                omitted.append({'package': package, 'position': position, **evidence})
            else:
                entries.append({'package': package, 'position': position})
        total = result.get('totals', {}).get(name)
        if type(total) is not int or total < max(positions):
            raise ValueError('Invalid source ranking total')
        snapshots.append({'list': name, 'checked_at': at, 'complete': True,
                          'expected_rows': len(entries), 'entries': sorted(entries, key=lambda x: x['position']),
                          'source_total': total, 'source_app_rows': len(ranks), 'excluded': omitted})
    return snapshots
