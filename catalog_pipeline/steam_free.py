"""Shared explicit Store appdetails free/paid observation; no Steam client dependency."""
from contextlib import nullcontext
import json
import time
import urllib.error
import urllib.parse
import urllib.request


def store_free_status(appid, deadline=None, timeout_context=None):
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
        if isinstance(data, dict) and type(data.get('steam_appid')) is int and data['steam_appid'] == appid and data.get('type') == 'game' and type(data.get('is_free')) is bool:
            return data['is_free']
    except urllib.error.HTTPError as error:
        error.close()
    except (OSError, ValueError):
        pass
    return None
