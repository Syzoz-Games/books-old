# Cycle 51 reliability repair — 2026-12-05

The old Google Play run 47532684776 was cancelled with the host pipeline paused.
Valid cycle 51 checkpoints, catalog records, and historical observations were preserved.

## Confirmed defects and changes

- AppStoreSpy's executor previously admitted work from 50 Play lanes into an unbounded queue with short deadlines. Admission is now bounded, duplicate identities join in-flight requests, and the dedicated release retry lane receives priority. Transient failures remain retry evidence, never a missing Play game.
- AppStoreSpy has an independent ceiling of one HTTP request per GitHub job (60 across 60 jobs). Google Play still uses 60 workers with 50 lanes each. The release retry batch is 10 identities; transient priority requests receive one bounded retry with jitter.
- Legitimate timezone-less ISO release values were rejected. They now preserve the supplied calendar day. Package identity, future dates, and malformed timestamps remain validated; `updated` is never used as an original release date.
- The canonical writer now batches existing child-row initialization, folds the checked timestamp into its existing parent update, and batches issue inserts/deletes. Stale and removed records retain their existing handling.
- Invalid AppStoreSpy responses log the package and precise validation failure without logging page bodies.

## Verification

- 168 Python tests passed, including concurrent admission, duplicate joins, expired budgets, retries, date parsing, checkpoints, and existing Play contracts.
- Seven isolated PHP checks passed: outcome batching, AppStoreSpy checks, worker patches, AppStoreSpy release precedence, regional release precedence, release search, and metrics writes.
- Identical 500-game inputs and observation timestamp: 17,071 to 15,111 SQL statement executions; 2.588 to 2.361 seconds in one isolated trial. All 11 resulting table hashes matched. This is not a production capacity guarantee.
- Deferred evidence for 50 identities uses one insert instead of 50, with preserved attempt counts and first-seen times. Invalid evidence is rejected before successful-observation cleanup.
- GitHub baseline run 47535927854: 11 dates, 4 source 404s, 3.839 seconds.
- First 600-game run 47536040898: 411 dates, 166 source 404s, 23 invalid responses; investigation confirmed the timezone-less parser defect.
- Second run 47536518173: 404 dates, 166 source 404s, 30 invalid responses concentrated in three whole runner partitions. One baseline assertion correctly failed. The exact cause of those responses was not established.
- Third run 47537119904 on commit bc92711: all 60 partitions succeeded, 428 dates and 172 source 404s, zero transient or parsing failures. Source 404 means absent from AppStoreSpy at that request, not removed from Google Play. External responses can still vary.

## Deployment and cleanup

Four host files were backed up, deployed while paused, and byte-verified:
`pipeline-issues.php`, `catalog-record-write.php`, `play-catalog-write.php`, and `appstorespy-checks.php`.
The queue drainer was restarted to load the deployed PHP.

9,672 obsolete cycle 49 queue rows were archived and verified before deletion
(7,671 completed and 2,001 queued). No cycle 51 queue rows or catalog/history records were deleted.
Archive outside the web root:
`/home/syzondmr/catalog-pipeline-release/cycle51-reliability-1796484259/superseded-cycle49-queue.jsonl.gz`.
SHA256: `e9cea27a69f9b828832e42418501367fbc3353a3c4f6aa3e456b5bb63607ddc7`.

The host retains its serialized canonical writer and bounded save queue. Backpressure remains intentional when collection exceeds durable write throughput. No assertion of unlimited host capacity or permanently error-free external services is made.
