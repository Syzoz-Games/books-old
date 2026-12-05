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

## Follow-up: hidden provider throttling confirmed

Verification run 47537321704 started all 60 workers and committed fresh AppStoreSpy dates through the canonical host writer. No worker or writer errors occurred before the operator paused/cancelled it for further diagnosis. Some entire runner partitions still received invalid responses.

The new logs showed null `pageProps.data`, not a date parsing failure. Read-only runs 47538038167 and 47538223451 reproduced this. The latter captured the actual error in the HTTP **200** page:
`{"message":"Too Many Requests","code":"too-many-requests"}`.
Responses were `cf-cache-status: DYNAMIC`; changing the page query did not recover them. This is AppStoreSpy throttling, not a host checkpoint rejection or evidence that the game is missing. Its exact rate quota and accounting scope are unknown.

The collector now recognizes this page-level rate limit as a retryable 429, opens the shared per-job circuit, and backs off for 60 seconds, then 120, 240, 480, up to 900 seconds if it persists. HTTP Retry-After is honored when supplied. A valid response resets backoff. No alternative IPs, accounts, or authenticated access are used to evade the limit.

The release-only lane waits during cooldown without consuming and deferring the entire candidate list. Other Google Play lanes continue. The 172-test suite covers hidden HTTP-200 throttling, no immediate retry storm, adaptive backoff, Retry-After, and preservation of queued candidates during cooldown.

Read-only run 47538726788 verified the final behavior across 60 workers: 378 dates, 152 source 404s, six recognized page-level 429s, one HTTP 403, and 63 requests prevented by cooldown. Zero malformed-response errors remained. Each throttled/denied worker made one request and then stopped requesting. Two strict known-date availability assertions failed because those workers could not access the source; this is reported explicitly rather than presented as universal source availability.

Normal cycle 51 run [47538872913](https://github.com/Syzoz-Games/books-old/actions/runs/47538872913) was dispatched by the host scheduler on commit `5a84816`, with the pipeline unpaused. Retry-only checks deferred by the cancelled runs were made eligible again; valid checkpoints and found/missing outcomes were retained.
