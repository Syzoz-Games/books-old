# Cycle 50 refresh stall — 2026-12-05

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
