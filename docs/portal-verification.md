# `/me` database pipeline panel verification

Verified locally on 2026-12-03. These tests do not invoke production pause/resume controls or restart collectors.

## Executable checks

- `node test_portal_panel.cjs`: uses the actual panel script in an isolated DOM/request harness. Confirms one status read at a time, 10-second polling, 15-second timeout, hidden-page abort, generation fencing of stale responses, no polling after unload, previous status retained on errors, explicit-only POST controls with CSRF, no duplicate pending commands, unknown progress remains unknown, paused active stages display Paused, and GitHub links reject other hosts/schemes/credentials. It also checks there are no old collector endpoints/reset actions in the new script.
- `php host/portal-status-test.php`: executes the actual status helper against isolated SQLite fixtures. Its PDO wrapper rejects non-SELECT prepared statements. Checks idle and active cycles, Play → Steam → Index → completed transitions, separate paused state, cycle-scoped page/batch/deferred counts, null/invalid run links, no wildcard or game-document reads, and bounded sanitized controller-log projection. Does not claim real MariaDB query latency; the status agent separately measured a read-only production query.
- `PORTAL_AUTH_GUARD=/tmp/portal-admin-session-fixture.php .venv/bin/python -m unittest test_portal_security -v`: eight local HTTP tests with a read-only copy of the actual production `Management/app/admin-session.php`, isolated admin SQLite database, fixture-only sign-in endpoint, and fixture status/control sinks. Confirms actual administrator session rejection, CSRF rejection, GET control rejection, method/content-type/body-size/JSON validation, legacy action rejection, safe status headers, and permitted pause routing. No real credentials or production database are loaded. Without the explicit guard path these network fixture tests skip during ordinary discovery.
- The controls agent owns `host/pipeline-control-state-test.php`, which tests the actual writer using connection-local temporary MariaDB tables and proves pause/resume preserve cycle state and reject legacy/reset/provider override actions.

## Deployment acceptance

Public `/me/sync.php` and `/me/sync-data.php` are thin wrappers into `Management/public`. Deploy new owning sources there and publish the new panel assets under `/public_html/me/assets`; changing a local source alone does not update `/me`. Preserve `admin-session.php`, private configuration, audit storage, and existing request guard. The new public endpoint must load the canonical `catalog-migration/pipeline-control-state.php` before handling controls.

Confirm authenticated live status uses schema 2 and the actual active cycle/run, browser console has no errors, light/dark/mobile layout is readable, old four-tab panel and old polling are absent, and outer workspace copy is updated. These browser/deployment checks are separate from the automated harness. Do not click production Pause/Resume merely to prove the controls: use the isolated fixture evidence unless a real action is intended.
