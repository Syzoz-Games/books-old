"""One bounded host tick: Play -> Steam -> finite indexing -> next cycle."""
import datetime as dt
import fcntl
import hashlib
import secrets
import tempfile
import json
import os
from pathlib import Path
import subprocess
import time
from urllib.error import HTTPError
from urllib.parse import quote
from urllib.request import Request, urlopen

WORKFLOWS = {'google_play': 'catalog-google-play.yml', 'steam': 'catalog-steam.yml'}


class GitHubRejected(RuntimeError):
    """A definitive dispatch rejection, safe to revoke before retrying."""
    def __init__(self, message, status=None):
        super().__init__(message)
        self.status = status


class GitHub:
    def __init__(self, token, repository):
        self.token, self.repository = token, repository
    def call(self, method, path, data=None):
        wire = None if data is None else json.dumps(data).encode()
        request = Request('https://api.github.com/repos/'+self.repository+path, data=wire, method=method,
                          headers={'Authorization': 'Bearer '+self.token, 'Accept': 'application/vnd.github+json',
                                   'X-GitHub-Api-Version': '2022-11-28', 'User-Agent': 'SyzozCatalogController',
                                   'Content-Type': 'application/json'})
        try:
            with urlopen(request, timeout=20) as response:
                raw = response.read(8_000_001)
        except HTTPError as error:
            code = error.code;error.close()
            error_type = GitHubRejected if code in (400, 401, 403, 404, 422, 429) else RuntimeError
            if error_type is GitHubRejected:
                raise GitHubRejected('GitHub returned HTTP '+str(code), status=code) from None
            raise error_type('GitHub returned HTTP '+str(code)) from None
        if len(raw) > 8_000_000:
            raise RuntimeError('GitHub response exceeds limit')
        return json.loads(raw) if raw else {}


class DispatchOutbox:
    """Private, fsync'd intent written before registering a ticket or calling GitHub."""
    def __init__(self, path=None):
        self.path = Path(path) if path is not None else None
        self.record = None
        if self.path is not None and self.path.exists():
            if self.path.is_symlink():raise RuntimeError('Dispatch outbox must be a private regular file')
            os.chmod(self.path, 0o600)
            self.record = json.loads(self.path.read_text())
    def save(self, record):
        self.record = dict(record)
        if self.path is None:return
        fd, temporary = tempfile.mkstemp(prefix='.dispatch-', dir=self.path.parent)
        try:
            with os.fdopen(fd, 'w') as stream:
                json.dump(self.record, stream);stream.flush();os.fsync(stream.fileno())
            os.replace(temporary, self.path)
            directory = os.open(self.path.parent, os.O_RDONLY)
            try:os.fsync(directory)
            finally:os.close(directory)
        finally:
            if os.path.exists(temporary):os.unlink(temporary)
    def clear(self):
        self.record = None
        if self.path is not None and self.path.exists():self.path.unlink()


def dispatch_key(ticket):
    return hashlib.sha256(ticket.encode()).hexdigest()[:12]


def timestamp(value):
    try:return dt.datetime.fromisoformat(value.replace('Z', '+00:00')).timestamp()
    except (AttributeError, TypeError, ValueError):return None


def step(control, github, ref='main', now=None, outbox=None, only_provider=None):
    if only_provider not in (None, 'google_play', 'steam'):
        raise ValueError('Invalid provider restriction')
    now = time.time() if now is None else now
    outbox = outbox if outbox is not None else DispatchOutbox()
    state = control({'action': 'status'})
    if int(state.get('paused', 0)):
        return {'state': 'paused'}
    if state.get('active_cycle') is None:
        started = control({'action': 'start'})
        if started.get('state') in ('busy', 'paused'):
            return started
        return {'state': 'started', 'cycle': started}
    cycle = int(state['active_cycle'])
    if only_provider and state.get('provider') != only_provider:
        return {'state':'provider_restricted','cycle':cycle,'only_provider':only_provider}
    if state['cycle']['state'] == 'index':
        return control({'action': 'index', 'cycle': cycle})
    provider = state['provider'];workflow = WORKFLOWS[provider]
    run = state.get('run')

    def dispatch(recover=False):
        pending = outbox.record
        if not pending or pending.get('cycle') != cycle or pending.get('provider') != provider:
            if recover:raise RuntimeError('Missing private dispatch recovery intent')
            sha = github('GET', '/commits/'+quote(ref, safe=''))['sha']
            pending = {'cycle':cycle,'provider':provider,'sha':sha,'ref':ref,'ticket':secrets.token_hex(32),
                       'created_at':now,'last_attempt_at':None,'attempts':0}
            outbox.save(pending)
        ticket = control({'action': 'dispatch-ticket', 'cycle': cycle, 'provider': provider,
                          'sha': pending['sha'], 'ticket': pending['ticket']})
        if ticket.get('ticket') != pending['ticket'] or ticket.get('dispatch_key') != dispatch_key(pending['ticket']):
            raise RuntimeError('Controller did not acknowledge the persisted dispatch identity')
        pending = {**pending, 'last_attempt_at':now, 'attempts':pending['attempts']+1}
        outbox.save(pending)
        try:
            github('POST', '/actions/workflows/'+workflow+'/dispatches',
                   {'ref': pending['ref'], 'inputs': {'cycle': str(cycle), 'dispatch_token': pending['ticket'],
                                                     'dispatch_key': dispatch_key(pending['ticket'])}})
        except GitHubRejected:
            revoked = control({'action': 'reject-dispatch', 'cycle': cycle, 'provider': provider,
                               'dispatch_key': dispatch_key(pending['ticket'])})
            if revoked.get('revoked'):outbox.clear()
            raise
        return {'state': 'redispatched_same_ticket' if recover else 'dispatched', 'cycle': cycle,
                'provider': provider, 'dispatch_attempt':pending['attempts']}

    if run is None:
        return dispatch()
    if run['run_id'] is None:
        # Recover dispatches whose HTTP acknowledgement was lost without starting a duplicate run.
        complete_lookup = False
        for page in range(1, 11):
            result = github('GET', '/actions/workflows/'+workflow+'/runs?event=workflow_dispatch&per_page=100&page='+str(page))
            runs = result.get('workflow_runs')
            if not isinstance(runs, list):raise RuntimeError('Invalid workflow run listing')
            for candidate in runs:
                if candidate.get('path') == '.github/workflows/'+workflow and candidate.get('event') == 'workflow_dispatch' and candidate.get('display_title', '').endswith(' · '+run['dispatch_key']):
                    attached = control({'action': 'attach-run', 'cycle': cycle, 'provider': provider,
                             'run_id': str(candidate['id']), 'dispatch_key': run['dispatch_key']})
                    if attached.get('attached') is not True:
                        return {'state': 'run_changed', 'cycle': cycle, 'provider': provider}
                    outbox.clear()
                    return {'state': 'observing', 'cycle': cycle, 'run_id': candidate['id']}
            dates = [timestamp(r.get('created_at')) for r in runs]
            if len(runs) < 100 or dates and all(t is not None and t < int(run['dispatched_at'])-60 for t in dates):
                complete_lookup = True
                break
        pending = outbox.record
        recoverable = pending and pending.get('cycle') == cycle and pending.get('provider') == provider and pending.get('sha') == run['expected_sha'] and dispatch_key(pending.get('ticket','')) == run['dispatch_key']
        if complete_lookup and recoverable and now-(pending.get('last_attempt_at') or pending['created_at']) >= 300:
            # A complete authoritative lookup found no run; replay the same persisted ticket.
            # GitHub is not exactly-once: a late duplicate must fail the host's first-run binding.
            return dispatch(recover=True)
        return {'state': 'awaiting_dispatch_visibility', 'cycle': cycle, 'provider': provider}
    outbox.clear()
    observed = github('GET', '/actions/runs/'+str(run['run_id']))
    if str(observed.get('id')) != str(run['run_id']) or observed.get('path') != '.github/workflows/'+workflow or observed.get('event') != 'workflow_dispatch':
        raise RuntimeError('Observed GitHub run does not match the authorized stage')
    attempt = observed.get('run_attempt')
    if type(attempt) is not int or attempt < 1:
        raise RuntimeError('GitHub returned an invalid run attempt')
    if attempt < int(run.get('run_attempt', 0)):
        return {'state': 'awaiting_run_attempt', 'cycle': cycle, 'provider': provider}
    if observed.get('status') != 'completed':
        return {'state': 'running', 'cycle': cycle, 'provider': provider, 'run_id': run['run_id']}
    if observed.get('head_sha') == run['expected_sha'] and attempt == int(run.get('run_attempt', 0)) and observed.get('conclusion') == 'success' and state['progress']['ready']:
        if only_provider:
            return {'state':'provider_complete','cycle':cycle,'provider':provider,'run_id':run['run_id']}
        return control({'action': 'advance', 'cycle': cycle, 'provider': provider,
                        'observed': {'run_id': str(run['run_id']), 'sha': observed['head_sha'],
                                     'attempt': attempt, 'dispatch_key': run['dispatch_key']}})
    finished = timestamp(observed.get('updated_at'))
    retry_delay = 60 if observed.get('conclusion') in ('failure', 'timed_out') else 300
    if finished is None or now-finished < retry_delay:
        return {'state': 'retry_backoff', 'cycle': cycle, 'provider': provider, 'conclusion': observed.get('conclusion')}
    # A single unreachable hosted runner must not recreate all sixty jobs.
    # GitHub retains successful job artifacts and schedules failed jobs anew.
    # New source revisions still require a fresh dispatch, never an old-code rerun.
    if observed.get('conclusion') in ('failure', 'timed_out') and attempt < 4 and observed.get('head_sha') == run['expected_sha']:
        latest = github('GET', '/commits/'+quote(ref, safe=''))['sha']
        if latest == run['expected_sha']:
            try:
                github('POST', '/actions/runs/'+str(run['run_id'])+'/rerun-failed-jobs', {})
            except GitHubRejected as error:
                if error.status != 422:
                    raise
                # GitHub can reject reruns (e.g. no rerunnable jobs). Do not
                # repeat that same rejected request forever. A concurrent/manual
                # retry may also cause 422, so re-read before replacing the run.
                fresh = github('GET', '/actions/runs/'+str(run['run_id']))
                if (str(fresh.get('id')) != str(run['run_id']) or
                        fresh.get('path') != observed.get('path') or
                        fresh.get('event') != 'workflow_dispatch'):
                    raise RuntimeError('Unexpected run while checking rejected retry')
                if fresh.get('status') != 'completed' or fresh.get('run_attempt') != attempt:
                    return {'state':'awaiting_run_attempt','cycle':cycle,'provider':provider}
                if fresh.get('conclusion') not in ('failure','timed_out'):
                    return {'state':'run_changed','cycle':cycle,'provider':provider}
                return dispatch()
            return {'state':'retrying_failed_jobs','cycle':cycle,'provider':provider,
                    'run_id':run['run_id'],'previous_attempt':attempt}
    # A ref may move between SHA lookup and dispatch. Such a run is never authorized
    # to write/advance, but must become terminal before a replacement is dispatched.
    # The prior run is authoritatively terminal. Preserve cycle/page/batch checkpoints on retry.
    return dispatch()


def main():
    root = Path(__file__).resolve().parent
    with (root/'pipeline-controller.lock').open('a') as lock:
        try:fcntl.flock(lock, fcntl.LOCK_EX|fcntl.LOCK_NB)
        except BlockingIOError:
            print(json.dumps({'state': 'busy'}));return
        settings_path = root/'pipeline-settings.json'
        settings = json.loads(settings_path.read_text()) if settings_path.exists() else {'repository': 'Syzoz-Games/books-old', 'ref': 'main'}
        private = json.loads((root.parent/'apkpure-catalog/play-history-control-private.json').read_text())
        github = GitHub(private['dispatch_token'], settings['repository'])
        def control(request):
            result = subprocess.run(['/usr/local/bin/php', str(root/'pipeline-controller.php')], input=json.dumps(request).encode(), stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=50)
            if result.returncode:raise RuntimeError('Database cycle controller failed')
            return json.loads(result.stdout)
        result = step(control, github.call, settings.get('ref', 'main'), outbox=DispatchOutbox(root/'pipeline-dispatch-private.json'), only_provider=settings.get('only_provider'))
        print(json.dumps(result), flush=True)


if __name__ == '__main__':
    main()
