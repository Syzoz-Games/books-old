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

## Live authenticated browser verification

After deployment, reloaded the existing authenticated Chrome `/me/#sync` tab. The owning iframe rendered the new three-stage panel and changed outer subtitle; old Catalog/Discovery/Ratings/Rankings tabs were absent. The iframe loaded only `assets/pipeline-panel.js?v=c24ad3fbc524`. Observed actual cycle 47 with 1,853/88,105 discovery pages and 90,372 processed identities; the run link updated from 47161592168 to 47164455696 during polling. The panel explicitly displayed the controller's retry-scheduled/last-run failure state rather than a fabricated success. These are point-in-time observations, not pipeline completion evidence.

Verified desktop dark and light appearance, then a 390×844 responsive viewport: outer client/scroll widths both390, iframe client/scroll widths both356, all three stage cards322px wide in a single stack. No horizontal overflow. Browser console error list was empty. Restored the original dark preference and viewport afterward. No production Pause/Resume controls were clicked. Browser access was via the existing authenticated user tab; no new credentials or permission grants were required.
