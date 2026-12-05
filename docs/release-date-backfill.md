# Independent release-date maintenance

The normal catalog pipeline remains paused while this maintenance workflow runs.
`catalog-release-dates.yml` starts exactly 60 AppStoreSpy workers. It snapshots all
saved Google Play identities, including removed games, and changes only confirmed
release-date columns and their provenance. Steam records are not queried against
AppStoreSpy. A missing date/listing preserves the saved date.

The snapshot at deployment contains 1,354,794 mobile records. One malformed legacy
package ID is explicitly excluded, without changing or deleting that game.

## Normal catalog behavior

- Existing-game refresh does not call AppStoreSpy or regional release projections
  and does not send release fields.
- New-game discovery still checks AppStoreSpy first and retains the existing
  Google Play fallbacks when no preferred date is available.
- The server enforces new-games-only release assignment, even for queued payloads
  from an older collector. Install-history saves also preserve existing release
  dates, including missing/fallback dates.
- The normal catalog no longer consumes existing-game release queues or waits for
  them before advancing. Their historical evidence is retained.

## Durable progress and limits

Each worker claims at most ten identities from its indexed partition. Leases,
outcomes, retry times, and idempotency hashes live in the database, not runner RAM.
A successful or missing result is terminal within that maintenance pass; resuming
does not fetch it again. Transient failures remain pending and retry in this same
backfill, independently of catalog cycles. Expired leases are recoverable.

The shared per-worker AppStoreSpy request limit and adaptive cooldown are retained,
including rate limits embedded in HTTP 200 pages. Cooldown happens before claiming
more work. No throttled game is marked missing merely to finish the workflow.

Each job checkpoints before GitHub's six-hour runtime limit. If any work remains,
the report says `active`/pending rather than falsely reporting a completed backfill.
Rerun the same workflow to resume the saved pass. The default also preserves a
completed pass; `new_run: true` explicitly starts another full pass only once the
previous one is complete. The workflow never resumes the normal catalog loop.

The HTTPS endpoint accepts the existing worker credential, rejects unauthenticated
requests, and requires the normal loop to remain paused. It exposes no general
metadata, SQL, or shell-write operation. Date writes invalidate relevant catalog
caches and preserve metrics, titles, availability, screenshots, and install history.

## Validation

197 Python checks passed, including source suppression during normal refresh,
bounded provider requests, source parsing, cooldown, interrupted-save replay,
and existing checkpoint/discovery contracts.

Five isolated PHP checks passed: the new backfill lifecycle, canonical worker
patches/date freezing, retired protocol write rejection, AppStoreSpy source
precedence, and existing metrics behavior.
The backfill test covers removed games, malformed identities, unchanged unrelated
fields, preserved dates on missing/throttled results, conflicting replays, expired
leases, completed-pass reuse, and the pause guard. Production unauthenticated POST
returned HTTP 403. Existing runtime files matched their expected repository baseline
before replacement and were backed up outside the web root.

Deployment backup: `/home/syzondmr/catalog-pipeline-release/release-only-1796489314`.

## Live start

[Run 47544306556](https://github.com/Syzoz-Games/books-old/actions/runs/47544306556)
started all 60 workers on commit `1dd9e97`, with no failed jobs at verification.
Database backfill run 1 contains 1,354,794 items. The first live progress check
confirmed 1,474 saved dates, 569 missing-source/date outcomes, 57 pending throttled
checks, and one malformed identity excluded. Normal catalog cycle 51 remains paused.
An EXPLAIN confirmed the claim uses `release_ready` and primary-key game lookups,
without a filesort. Confirmed dates were saved for removed listings while their
removed availability remained unchanged.
