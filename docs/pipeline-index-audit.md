# Pipeline indexing verification — 2026-12-03

## Deployment follow-up

The staged-only deployment notes below describe the earlier audit. Live SHA-256 verification now matches the repository for `pipeline-index.php`, `pipeline-cycle.php`, `search-sync.php`, `maintenance-gate.php` and `pipeline-cleanup.php`. Bounded cleanup has also been deployed; it preserves active/pending work, the recent terminal cycles and required ownership source receipts. This closes the earlier receipt-retention implementation gap.

Production follow-up, December 4: cycle 47 completed Google Play, Steam and indexing. Steam run 47408695805 attempt 2 succeeded; the normal controller then advanced to indexing. Bounded controller ticks drained the captured search revisions and growth work. MariaDB reports cycle 47 `done`, its index run `ready`, both completed at Unix timestamp 1796413756, and zero remaining captured search items. The final growth tick reported zero pending calculations. SQLite reports both `ready=1` and `similar_ready=1`. The normal controller subsequently started cycle 48 in `play`. Exact observed receipts are recorded in `benchmarks/steam-recovery-2026-12-04.json`.

## Fixes

- Ordinary `catalog-maintenance.php` now defers when any cycle is active, including a paused active cycle. It performs neither search nor growth maintenance in that case.
- New `maintenance-gate.php` shares the same nonblocking file lock between ordinary maintenance, finite pipeline indexing and `pipeline_start_cycle`. This closes the race in which a collection could start after cron checked `active_cycle` but before cron finished indexing. A busy start reports `state=busy, reason=maintenance`; the scheduler must retry a later tick.
- Exact search-queue revision acknowledgement and captured-scope acknowledgement now commit in one MariaDB transaction after the SQLite transaction commits. A newer queued revision survives acknowledgement of an earlier indexed row.

## Evidence

- Local PHP lint passed for the modified modules.
- `host/maintenance-gate-test.php` passed locally and on the host: idle maintenance permitted; active cycle deferred; missing control fails closed; a second process cannot acquire the held lock; released lock can be reacquired.
- Stage-only direct test held the maintenance lock, called the actual `pipeline_start_cycle`, and received `busy` before any database work.
- Expanded `host/pipeline-index-test.php` passed in `/home/syzondmr/catalog-index-verify`. It uses a separate temporary SQLite index and isolated MariaDB test queue, never the production search index. Verified captured-scope completion, newer unscoped work preservation, exact revision acknowledgement, indexed deletion, post-commit edit preservation, replay after a committed SQLite write, and orphan-scope recovery after an old split acknowledgement. Test queue and temporary index were removed afterward.
- Read-only inspection of live MariaDB triggers confirmed search work is queued only for game inserts/deletes or changes to package, title, developer or platform. Rating/install-only changes do not force a full search rebuild.
- Growth maintenance uses a fixed captured timestamp. Every recalculation schedules its next boundary strictly after that timestamp (or clears it); newer ordinary history writes calculate against their current time. The scope therefore does not expand merely because wall-clock time passes during indexing.

## Bounds and deployment

Search synchronization reads at most 500 source rows per batch, commits SQLite before acknowledging MariaDB, and checks a soft wall-clock budget between batches. Growth refresh is bounded to 200 game IDs per transaction. SQL/lock duration can exceed a soft per-loop budget; this is not a hard real-time guarantee or a 60-worker load certification.

Candidate files were copied to `catalog-pipeline-stage`; no production maintenance/index job was launched and no production control state was changed. Deploy `maintenance-gate.php` before its consumers: `catalog-maintenance.php`, `pipeline-index.php`, `pipeline-cycle.php`. Deploy updated `search-sync.php` together with the pipeline rollout.

Remaining cross-pipeline retention task: completed cycle/batch/discovery/run receipts currently accumulate indefinitely. Add bounded pruning of terminal cycles older than a documented retention window, never active/pending cycles, preserving the recent daily ownership source receipt. Index scope rows themselves are consumed as acknowledged. This broader cleanup belongs in the controller, not an isolated index-only deletion.
