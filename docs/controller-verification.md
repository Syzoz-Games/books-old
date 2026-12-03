# Controller verification

The candidate controller remains staged; no production dispatch or scheduler deployment was performed by this audit.

## Fixed defects

- A branch move between commit lookup and workflow dispatch previously stranded the cycle: the run was excluded from discovery by its changed SHA. Recovery now locates the exact dispatch correlation key, observes that run, never authorizes/advances the wrong SHA, and replaces it only after GitHub reports terminal completion and the retry backoff expires.
- Stage advancement now carries the polled run ID, SHA, attempt and dispatch key. A controller helper verifies them again under the control/run transaction locks before calling the stage transition, so a newer attempt, rotated ticket or pause cannot be overlooked by a stale poll result.
- Idempotent run attachment no longer mistakes MySQL's zero changed-row count for failure when the correct run was already attached.
- A maintenance-busy cycle start is reported as busy instead of incorrectly reporting that a new cycle started.
- Private dispatch intent is fsync'd to a mode0600 outbox before ticket registration or the GitHub request. Re-registering that prepared ticket preserves an existing run binding. After a complete paginated run lookup finds no corresponding run and a five-minute visibility grace passes, the same ticket can be resent; it is never silently rotated on an ambiguous network result. Bound-run observation clears the private outbox.
- Worker authorization checks before processing, then rechecks current active-cycle and run identity with shared locks immediately before committing DB-only work. This preserves rotation/pause fencing while avoiding holding the run lock ahead of the action's control lock for its entire duration.
- Malformed scalar/list SSH envelopes return a rejected request rather than a retryable internal error.

## Validation

- 24 Python scheduler tests pass, including crash-before-registration recovery, private file permissions, same-ticket resend, incomplete-listing/no-resend, wrong-SHA terminal recovery, exact attempt fencing, and busy start.
- Staged PHP run-binding test uses a rolled-back transaction: wrong run/SHA/attempt/ticket rejection, prepared-ticket idempotence, paused transition, and atomic advance proof checks pass.
- Staged restricted receiver probe verifies upload authentication, forced command allowlist, retired legacy mutation rejection, controller action rejection, and malformed envelopes; no installed receiver is changed.

## Limits

GitHub workflow dispatch is not an exactly-once API. A delayed accepted run could appear after a complete recovery lookup and same-ticket resend. Only the first run to bind that ticket is authorized; another run must fail preparation rather than write data. This contains the data risk but cannot guarantee that no redundant GitHub run is ever created. API pagination that cannot prove a complete absence is not grounds for redispatch. Actual new-workflow end-to-end GitHub validation remains the root rollout's responsibility.
