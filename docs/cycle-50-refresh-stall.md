# Cycle 50 refresh stall — 2026-12-05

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
Live verification of the replacement run is required before declaring recovery.
