# Cycle 50 refresh stall — 2026-12-05

## Startup failures in workers 18 and 46

Run `47523582764`, jobs `145685079719` and `145685079862`, failed before
`parallel_start` during `bind_run`. Both exhausted the 90-second window with
`Unmarked upstream HTTP 403`; this is distinct from an origin authentication
rejection and from the previous lease conflict. The exact upstream issuer/rule
is not established. cPanel UAPI could not run in this account's jailed environment
(`/usr/local/cpanel/cpanel` unavailable); no security configuration was changed.

Commit `11f3387` increases the bounded startup retry window to 300 seconds while
preserving identical credentials, jitter/backoff and immediate origin rejection.
59 scheduling, transport and parallelism tests passed, including recovery after
150 seconds, bounded persistent failure and immediate origin-auth failure.
This is a recovery improvement, not proof that the upstream block is eliminated.

Left the other 58 workers running: at 13:24:21 UTC, 72,936 sitemaps were complete
and all 27,093 saved-game batches remained done. The current run uses the prior
commit; the host's next checkpointed retry will use the startup improvement and
cover the failed partitions without repeating committed catalog writes.

## Follow-up: expired upload leases killed discovery lanes

By 13:06 UTC, all 27,093 saved-game batches were committed, the saved-game scan
was drained, and 131,143 AppStoreSpy provenance rows existed. Discovery was only
34,694 completed sitemaps. Run `47504703816` had failed all 60 worker jobs.
The origin logged 2,630 ownership rejections at
`checkpoint-queue-integration.php:13`; worker 0 lost 47 of its 50 lanes to HTTP
422 and worker 1 lost 44. Completed batches and observations remained intact.

The queue's approximately 2,000 accepted batches share one canonical DB writer.
Ready uploads waiting outside that queue could wait longer than their ten-minute
claim lease. Another lane reclaimed the batch; the stale upload was correctly
rejected, but its worker treated the race as fatal and abandoned its remaining
discovery partition. Retaining payloads across waits without renewing their
leases did not handle this case.

Fix `6849492`:
- After run authorization, current lease ownership and complete payload coverage
  validation, a full queue renews the owner's lease for 600 seconds. Renewal
  commits before the retryable capacity exception is raised; no false queue
  acceptance or catalog write occurs.
- A reassigned lease returns an explicit origin-marked HTTP 409. The client
  clears only that stale claim/payload and continues. Unknown 409s, malformed
  payloads and authentication failures remain hard errors; stale data is never
  applied and a stale owner cannot renew the new owner's lease.
- 171 Python tests and isolated MariaDB lease/backpressure regressions passed.
  Both deployed host files passed PHP lint and exact byte verification.

Backup: `/home/syzondmr/catalog-pipeline-release/cycle50-lease-1796476222`.
Resumed cycle 50 using
https://github.com/Syzoz-Games/books-old/actions/runs/47523582764 .
All completed saved-game work is retained; the resumed run covers outstanding
discovery/release work. This fixes fatal lease races; it does not make the
canonical database writer parallel or establish full-cycle completion.

## Confirmed root cause

The fresh restart superseded cycle 49 while preserving **2,001 queued uploads**.
Intake counted all cycles against a global 2,000-item high-water limit, whereas
the drainer processes only the active cycle. Thus cycle 50's empty queue was
permanently reported full. Preserving the old uploads without scoping capacity
caused the stall; the user correctly suspected old server batches.

Temporary, authenticated server tracing confirmed 2,849 of 3,000 sampled
requests were async submissions rejected with 503 after entering the handler;
they were not merely waiting for the writer lock. `CheckpointQueueFull` maps to
the same busy response as admission contention, hiding the distinction in the
original worker log. No credentials or game payloads were traced.

Fix `0b4e782`: count pending intake only for the authorized active cycle/provider,
matching the drainer's scope and existing queue index. Keep every old payload.
The isolated MariaDB regression reproduced failure with the old code and passed
with the fix: old payloads unchanged, fresh-cycle acceptance and replay succeed,
and a genuinely full active queue still applies backpressure.

Deployed the host fix without restarting the replacement run. Within 17 seconds,
23 batches completed, 1,629 queue entries were pending, and AppStoreSpy source
rows increased from 2 to 29. Drainer retry errors remained zero. This immediate
recovery confirms the queue-capacity diagnosis. Host backup:
`/home/syzondmr/catalog-pipeline-release/cycle50-queue-1796463466`.

Follow-up at 09:39:04 UTC: 119 batches committed, 2,000 active queue entries
(one processing), 63 AppStoreSpy source rows, all 60 GitHub workers running and
no jobs marked failed. Queue capacity now represents real active work and drains
continuously; completed batches increased by 96 in the intervening 61 seconds.

Replacement run: https://github.com/Syzoz-Games/books-old/actions/runs/47504703816
uses client fix `6b80cac`; the live host uses the subsequent queue-capacity fix.
Cycle 50 checkpoints and normal loop are retained. Temporary trace instrumentation
was removed and the public endpoint restored byte-for-byte after diagnosis;
the private trace remains at `catalog-migration/checkpoint-trace.ndjson`.

## Investigation and contributing retry defect

Run `47501556098` had 60 running workers, progressing sitemap receipts, but no
completed saved-game refresh batches after 23 minutes. The server showed 7,094
leased batches, 6,556 reclaimed batches and no cycle-50 durable queue entries.
These were fresh cycle-50 leases, not cycle-49 cached work.

Paused the controller and canceled the stalled run to release GitHub job logs.
Worker 0 (`145616586697`) recorded 305 `refresh_pending` messages: 136 local
checkpoint queue waits, 158 origin writer-slot capacity waits and 11 interrupted
checkpoint connections. Its provider fetches and release fallback parsing ran.
The 422 errors at cancellation occurred after the pause; they do not explain the
earlier stall. Raw diagnostic log: `/tmp/cycle50-worker0.log` on the workstation.

The worker previously kept the claim and fetched payload only in one `run()`
call. A checkpoint timeout escaped that call, discarded the payload and let the
scheduler run discovery before allocating another batch. Expired leases were
eventually claimed again. The local serialized queue treated refresh saves like
new claims, allowing 49 other lanes' allocation requests ahead of a ready save.

Changes:
- Retain a claimed batch and the exact fetched submission across scheduling
  slices. Clear them only after a validated committed/durable-queued receipt.
- Retry a ready payload before spending another slice on discovery/region work.
- Round-robin regional requests, ready refresh saves and bulk requests, retaining
  FIFO within each class and one host connection per GitHub job.
- Include the action in checkpoint timeout diagnostics and log refresh receipts
  without credentials or lease tokens.

Validation: 162 worker, parallelism, scheduling, Steam compatibility, Play
contract and release-source tests passed. Regression cases reproduce a full
upload timeout, then verify identical replay with one provider fetch; preserve
a claimed batch across a provider deadline; and schedule a ready save ahead of
queued claims. Production remains 60 runners with 50 fetch lanes each.

The change does not bypass server authentication, lease ownership, connection
limits or canonical writer serialization. Existing checkpoints are preserved.
The retry changes alone did not unblock intake; the subsequent capacity fix
above was necessary. Initial successful writes are verified, not full-cycle completion.
