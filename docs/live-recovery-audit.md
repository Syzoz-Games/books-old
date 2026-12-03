# Live recovery audit — 2026-12-03

Read-only audit of the current pipeline implementation and actual GitHub/host state. No deployment, control mutation, cancellation or dispatch was performed by this audit.

## Verified state and gates

At inspection, cycle 47 remained in the Play stage with `ready=false`, `discovery_done=false`, `scan_done=false`, and cursor 0. GitHub run 47161592168 was terminal/cancelled. The saved run identity still referenced that terminal run; no Steam stage was started. This demonstrates that cancellation did not advance the pipeline or delete its cycle. It does not prove a successful complete cycle.

The scheduler requires both the exact GitHub run/attempt/SHA success and host `progress.ready` before advancing. It observes an existing run until terminal, then applies a 300-second retry delay. A replacement dispatch retains the cycle and changes its run ticket. Private dispatch intent is persisted before registration/HTTP, and ambiguous dispatch recovery reuses the same ticket. The existing 24 scheduler tests pass, including stage gates, pause, wrong SHA/attempt, durable outbox recovery and bounded absence lookup.

New dispatches create new artifact names based on run ID and rerun preparation. Failed-job reruns within one run reuse that run's plan/artifacts; the YAML retention is two days. An expired-artifact failed-only rerun can fail, but the host's later replacement full run rebuilds artifacts rather than depending on them indefinitely.

## Confirmed remaining starvation defect

`catalog_pipeline.jobs.work` loops through all assigned discovery pages before constructing the refresh worker. Any `PendingWork` from one page exits that function immediately. A persistent malformed new listing therefore prevents the same slot from attempting later discovery pages and from refreshing existing saved games on every retry.

An isolated reproduction mocked only the first discovery page to raise `PendingWork` and used a plan with pages 0, 60 and 120 assigned to slot 0. Result:

```
discovery_calls: 1
later_assigned_pages_attempted: false
refresh_worker_created: false
```

This matters to the observed production failures: invalid install fields were encountered in several slots before refresh began. Fixing those specific parser variants addresses their immediate cause, but it does not remove the structural starvation path for the next malformed listing.

Recommended correction: leave failed page receipts unfinished, continue other pages within a bounded discovery budget, reserve time for saved-game refresh, and report pending work based on real receipts. Never convert an unresolved page into a successful exclusion or mark the provider ready solely because a worker reached its time limit. This correction needs integration tests covering a poisoned first page, later successful pages, refresh execution, and deadline exhaustion.

## Limits

No claim that all upstream errors are recoverable or that the full cycle succeeds. No broad live load test or full discovery scan was performed. Google sitemap manifests are pinned for a cycle; if Google removes an old snapshot during a long-running cycle, the existing code has no explicit manifest rollover recovery. That is a source-retention risk, not a presently reproduced 404 after the filename-padding fix.

## Implemented correction (local, not deployed by this audit)

`jobs.work` now reserves half its runtime for saved-game refresh. Play discovery initially receives the first half; Steam discovery receives the first quarter and ranking/ownership collection shares the pre-refresh half. Ranking remains before ownership. A bounded page `PendingWork`/network error retains that page as unfinished and proceeds to other assigned pages. Pending ranking/owner phases likewise cannot consume the refresh reservation. The refresh phase then runs; if it drains with spare time, one additional pass attempts remaining discovery pages. Any still-pending page or phase raises `PendingWork`, so this scheduling change cannot falsely satisfy provider completion.

Five new orchestration regressions cover poisoned-page isolation, reserved refresh budget and spare-time borrowing, transient page recovery, ownership starvation, and incomplete refresh not reporting success. All 16 job tests passed. The full current repository suite ran 185 tests successfully with eight portal-auth tests skipped because their separate auth fixture environment was not supplied. These tests prove orchestration behavior, not upstream availability or a complete production cycle.
