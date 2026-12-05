"""Read-only GitHub diagnostic; host application is a separate owner action."""
import json
import os
from pathlib import Path
from .play import request_body
from .worker import fetch_play


def main():
    package = os.environ['TEST_PACKAGE']
    request_body([package])
    records, errors = fetch_play([package],discovery=True)
    if errors or set(records) != {package} or not isinstance(records[package].get('play'), dict):
        raise RuntimeError('Expected exactly one successful live game observation')
    envelope = {'schema': 1, 'kind': 'google_play', 'details_mode': 'worker_patch', 'records': records}
    Path('single-game-observation.json').write_text(json.dumps(envelope))
    play = records[package]['play']
    print(json.dumps({'package': package, 'release_date': play.get('release_date'),
                     'release_source': play.get('release_source','google_play'),
                     'release_ts': play.get('release_ts'), 'release_fallback_ts': play.get('release_fallback_ts'),
                     'checked_at': play.get('checked_at')}))


if __name__ == '__main__':
    main()
