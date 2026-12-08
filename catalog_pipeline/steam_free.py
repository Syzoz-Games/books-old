"""Shared verified Store appdetails observations; no Steam client dependency."""
from contextlib import nullcontext
import json
import time
import urllib.error
import urllib.parse
import urllib.request


def store_listing_status(appid, deadline=None, timeout_context=None):
    # Optional StoreBrowse protobuf-field absence alone does not prove paid.
    remaining = 8 if deadline is None else deadline-time.monotonic()
    if remaining <= 1:
        return None
    timeout = min(8, remaining)
    url = 'https://store.steampowered.com/api/appdetails?' + urllib.parse.urlencode({'appids': appid, 'cc': 'us', 'l': 'english'})
    try:
        bound = timeout_context(timeout, OSError('Store free-status request timed out')) if timeout_context else nullcontext()
        with bound:
            with urllib.request.urlopen(url, timeout=timeout) as response:
                raw = response.read(1_000_001)
        if len(raw) > 1_000_000:
            return None
        reply = json.loads(raw)
        item = reply.get(str(appid)) if isinstance(reply, dict) else None
        data = item.get('data') if isinstance(item, dict) and item.get('success') is True else None
        if isinstance(data, dict) and type(data.get('steam_appid')) is int and data['steam_appid'] == appid and data.get('type') == 'game':
            return listing_status_fields(appid, reply)
    except urllib.error.HTTPError as error:
        error.close()
    except (OSError, ValueError):
        pass
    return None


def listing_status_fields(appid, document):
    """Only explicit fields from the matched appdetails game can supplement a listing."""
    entry = document.get(str(appid)) if isinstance(document, dict) else None
    data = entry.get('data') if isinstance(entry, dict) and entry.get('success') is True else None
    if not isinstance(data, dict) or type(data.get('steam_appid')) is not int or data['steam_appid'] != appid or data.get('type') != 'game':
        return None
    out = {}
    if type(data.get('is_free')) is bool:
        out['is_free'] = data['is_free']
    price = data.get('price_overview')
    if out.get('is_free') is False and isinstance(price, dict):
        final = price.get('final'); formatted = price.get('final_formatted'); currency = price.get('currency')
        if (type(final) is int and 0 <= final <= 9007199254740991
                and isinstance(currency, str) and len(currency) == 3 and currency.isascii() and currency.isupper()
                and currency.isalpha() and isinstance(formatted, str) and 0 < len(formatted.strip()) <= 255
                and not any(ord(char) < 32 or ord(char) == 127 for char in formatted)):
            out['price'] = formatted.strip()
    from steam_releases import release_fields
    try:
        release = release_fields(appid, document, int(time.time()))
    except (ValueError, TypeError, OverflowError):
        release = None
    if release is not None:
        out['coming_soon'] = release['coming_soon']
        out['release_label'] = release['release_label']
        if release['release_ts'] is not None:
            out['release_ts'] = release['release_ts']
    # These independent optional observations share the same verified response.
    for field in ('genres', 'categories'):
        entries = data.get(field)
        if isinstance(entries, list) and len(entries) <= 1000 and all(
            isinstance(entry, dict) and isinstance(entry.get('description'), str)
            and 0 < len(entry['description'].strip()) <= 700 for entry in entries
        ):
            out[field] = list(dict.fromkeys(entry['description'].strip() for entry in entries))
            # Numeric feature IDs, not translated labels, own the commerce flag.
            # A complete empty list explicitly clears IAP; missing/partial IDs
            # cannot prove that a previously saved feature disappeared.
            if field == 'categories' and all(type(entry.get('id')) is int and entry['id'] >= 0 for entry in entries):
                out['iap'] = any(entry['id'] == 35 for entry in entries)
    achievements = data.get('achievements')
    total = achievements.get('total') if isinstance(achievements, dict) else None
    if type(total) is int and 0 <= total < 2**32:
        out['achievements'] = total
    return out or None


def store_free_status(appid, deadline=None, timeout_context=None):
    """Legacy callers retain the boolean contract without a second network request."""
    status = store_listing_status(appid, deadline, timeout_context)
    return status.get('is_free') if isinstance(status, dict) else None
