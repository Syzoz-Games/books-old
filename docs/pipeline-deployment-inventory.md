# Pipeline deployment inventory — read-only verification 2026-12-03

No deployment, dispatch, cron edit, control mutation or schema mutation was performed for this inventory.

## Verified current state

MariaDB control is paused=1, active_cycle=NULL. All operational tables/columns from pipeline-schema.sql, pipeline-runs-schema.sql, pipeline-owners-schema.sql, pipeline-index-schema.sql, pipeline-issues-schema.sql and ranking-receipts-schema.sql are present. Discovery plans/pages (including packages, processed, last_package and replay receipt fields) are present. Owner columns first_observed_at, reserved_at, last_identity_hash are present. review_samples is present. games.release_basis already allows `update`. No additional missing schema requirement was found in this inventory; this checks existence, not every index/type.

The production pipeline controller/scheduler/protocol files are absent. Production maintenance is still the old version. Existing cron runs ordinary catalog-maintenance every minute; both legacy scheduler/index cron entries are commented out. No pipeline cron exists. Production pipeline-settings.json is absent.

Existing authorized SSH key forces `/usr/local/bin/php /home/syzondmr/steam-explorer/ssh-receiver.php`. This installed receiver differs from the candidate. The destination is **steam-explorer**, not steam-catalog. Required upload_token and dispatch_token private-config keys exist; no values were printed.

## Local candidate -> production destination

All following `host/` files go to `/home/syzondmr/catalog-migration/` with the same basename. Each currently matches its staged copy in `/home/syzondmr/catalog-pipeline-stage/`:

- New runtime: pipeline-claims.php, pipeline-cleanup.php, pipeline-controller.php, pipeline-cycle.php, pipeline-discovery.php, pipeline-index.php, pipeline-issues.php, pipeline-owners.php, pipeline-protocol.php, pipeline-rankings.php, pipeline-runs.php, pipeline-submit.php, pipeline_scheduler.py, maintenance-gate.php, play-worker-patch.php, steam-rating-fields.php.
- Changed shared runtime: catalog-maintenance.php, catalog-record-write.php, mobile-write.php, niche-input-change.php, play-catalog-write.php, review-history.php, search-sync.php, steam-catalog-write.php, steam-detail-write.php, steam-metrics-update.php, steam-update-batch.php, update-envelope.php.
- Separate forced receiver: `host/ssh-receiver.php` -> `/home/syzondmr/steam-explorer/ssh-receiver.php`, after its production pipeline dependencies exist.

Host-only dependencies already exist in both stage and production and are byte-identical: bootstrap.php, transactions.php, generation.php, growth-maintenance.php, history-write.php, rankings-write.php, steam-release-write.php, play-observation.php, version-write.php, apk-write.php. Preserve these host-owned files and private connection.json; do not replace the runtime directory wholesale. This closure is the pipeline/controller/cleanup/shared-maintenance dependency graph, not the separately owned frontend/MCP deployment inventory.

Deploy maintenance-gate.php before its consumers. Keep control paused throughout installation. Back up overwritten runtime/receiver outside webroot; install files atomically. No test scripts need installation as public runtime.

## Scheduler/cron setup still needed

Use `/home/syzondmr/trends-runtime/bin/python` (verified present); system Python is too old for the candidate. Scheduler uses `/usr/local/bin/php` internally. Optional private `/home/syzondmr/catalog-migration/pipeline-settings.json` contains only `{"repository":"Syzoz-Games/books-old","ref":"main"}`; these are already its defaults.

The scheduler automatically creates pipeline-controller.lock and private mode0600 pipeline-dispatch-private.json. Its dispatch token is read from existing `/home/syzondmr/apkpure-catalog/play-history-control-private.json`; receiver token from existing `/home/syzondmr/steam-catalog/private.json`. Do not place token values in cron or arguments.

Proposed cron commands, after bounded workflow verification and explicit rollout sequencing:

```
* * * * * /home/syzondmr/trends-runtime/bin/python /home/syzondmr/catalog-migration/pipeline_scheduler.py >>/home/syzondmr/catalog-migration/pipeline-controller.log 2>&1
17 * * * * /usr/local/bin/php /home/syzondmr/catalog-migration/pipeline-cleanup.php >>/home/syzondmr/catalog-migration/pipeline-cleanup.log 2>&1
```

Retain the existing bounded maintenance cron with the updated gated implementation. Keep legacy collection cron commented. Arrange bounded log retention. Installing cron alone must not unpause collection. Scheduler status while paused is safe; do not run it unpaused merely to test installation because it can start/dispatch real work.

## Safe targeted verification

From stage:

```
/usr/local/bin/php pipeline-runs-test.php
/home/syzondmr/trends-runtime/bin/python receiver-stage-test.py
/usr/local/bin/php pipeline-auth-race-test.php
/usr/local/bin/php -l pipeline-controller.php
/usr/local/bin/php -l ssh-receiver.php
```

Run-binding test rolls back its DB fixture; receiver test uses a temporary staged receiver and rejects mutations; auth race test creates/deletes only isolated verify_concurrency_fence_* tables. All passed during this audit. The auth race proves ticket rotation and pause between preauth/final check roll back the write, and normal claim commits. Local `python3 -m unittest test_pipeline_scheduler.py` passes 24 tests.

Do not run pipeline-index.php/controller index against the live index as a smoke test. The indexing agent's safe fixture is `/home/syzondmr/catalog-index-verify/pipeline-index-test.php`, with isolated queue and temporary SQLite path; preserve its fixture configuration.

Actual restricted-key transport-health and real new-workflow execution remain rollout validation, not yet proven by receiver-stage-test. GitHub dispatch can create a delayed duplicate run after resend; first-run ticket binding fences it from database writes, but exactly-once run creation is not promised.
