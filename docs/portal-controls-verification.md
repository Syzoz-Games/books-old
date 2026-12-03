# Portal pipeline controls verification

The `/me` sync controls accept only an exact JSON object with `action` equal to `pause` or `resume`. The public endpoint remains responsible for admin authorization, CSRF, method/content-type/body-size validation and audit logging. Unknown legacy controls and extra fields are rejected before any database work.

Runtime files:

- `host/pipeline-control-state.php` → `/home/syzondmr/catalog-migration/pipeline-control-state.php`
- `host/portal/app/pipeline-control.php` → `/home/syzondmr/Management/app/pipeline-control.php`

The canonical helper requires the existing `transactions.php`. The endpoint must load the canonical helper before calling `management_pipeline_action(PDO, array)`.

The helper locks the existing `pipeline_control` row and changes only `paused`. It preserves the active cycle, tickets, receipts, catalog data, history and index state. Repeating the same action is idempotent. Resume checks that a saved active cycle has an active Play, Steam or indexing state; orphaned/completed state fails closed. No web request dispatches work or creates a new cycle. The host scheduler handles continuation on its next tick.

Pause is not GitHub cancellation. It prevents future host dispatches and rejects subsequent authenticated worker writes. Already-running jobs may finish or fail on their next checkpoint; a resumed scheduler retains all acknowledged checkpoints and can retry terminal runs. The API explicitly returns `github_jobs_cancelled: false` and `checkpoints_preserved: true`.

## Evidence

`host/pipeline-control-state-test.php` passed using connection-local TEMPORARY tables shadowing only the control/cycle/run tables. The production cycle was not modified. The fixture verifies pause/resume, idempotence, ticket/cycle preservation, idle resume deferring creation to the scheduler, unknown/extra action rejection and missing-state failures. PHP lint passed for both runtime files.

Source was copied to `/home/syzondmr/catalog-pipeline-stage` only. No production deployment, live control invocation or GitHub cancellation was performed by this agent. Endpoint authorization/CSRF integration is verified separately by the portal endpoint and verification agents.
