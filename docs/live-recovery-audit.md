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

Saved-game refresh now starts first. Refresh slices alternate with bounded discovery, rankings and ownership work. Failed pages move behind other assigned pages, remain unfinished on the host, and receive a final longer attempt when other lanes drain. Slow ranking partitions receive increasing allowances and may borrow the remaining job budget. Only explicit host drained/done receipts complete those lanes.

Known clean boundaries use a distinct budget-exhaustion exception. Workers ending only because of that budget write a provenance-bound checkpoint report and exit successfully with unfinished phases still explicit. Unresolved provider, validation or host acknowledgement errors remain failures, including errors from an earlier slice followed only by a clean timeout. They clear only when that lane successfully completes. Conservative mid-request deadlines remain failures when their cause cannot safely be distinguished.

Every worker artifact contains its report; Steam artifacts contain a real ranking partition only when its collection completed. Finalization requires all 60 valid same-run/SHA reports. Any checkpointed report produces ready:false without assembling or publishing incomplete rankings. A fully complete report set still requires the original database receipt gates. The host scheduler continues to require workflow success and database readiness before advancing.

The full current Python suite ran 213 tests successfully with eight portal-auth fixture tests skipped. Regression checks cover early refresh, poisoned-page isolation, deadline fairness, slow-page borrowing, strict completion, clean budget versus genuine failure, report identity and missing artifacts, incomplete ranking assembly prevention, and preservation of job SSH cleanup. These tests prove local orchestration behavior, not upstream availability or a completed production cycle.
