# Discovery RPC throughput audit

Verified 2026-12-03. No production deployment by this audit.

The prior Play path made two fixed host requests per unfinished page (saved state and registration), then two requests per 50-ID chunk (known identities and submission). This is `2 + 2 × ceil(page identities / 50)` requests. Every request launches PHP through a forced-command SSH channel and independently validates the upload token, cycle, run, attempt and ticket.

A read-only sample of cycle 47 contained 3,644 registered pages, 176,946 identities and 5,049 chunks. The prior request pattern would require 17,386 host requests for those page sizes, excluding retries. This is a code-derived baseline, not a claim that all historical requests used that version. Page sizes ranged from 25 to 74 in this sample.

Implemented reductions:

- Query up to 50 assigned page numbers at once using the existing cycle/provider/page primary key. The worker passes the partition stride; no whole-catalog scan is used. Only authoritative completed receipts are skipped. Partial pages still verify the original page hash and resume from the registration response's current cursor.
- Send the complete downloaded page identity list with registration when it contains at most 1,000 IDs. The host verifies count, unique sorted identities, package syntax and full SHA-256 against the registered page. It returns the known identities for the current cursor's first 50-ID chunk. Play identity lists are not stored in operational tables. Larger pages use the existing bounded lookup path.
- Leave submissions, per-chunk receipts, replay hashes, final authorization and stage completion checks unchanged. Neither optimization reports unresolved pages as complete.

For the observed size distribution, these changes remove roughly 41% of the original host requests, depending on partition boundaries. Completed-page retries reduce from one request per page to one per 50 assigned pages. These are RPC-count reductions, not measured end-to-end speedups.

Transport evidence: three existing admin-multiplexed read-only calls measured 1.287–1.758 seconds wall time while their PHP/database portion took 1.3–8.1 milliseconds. This local-to-host route does not measure GitHub runner latency or cold SSH authentication. Root separately added per-job SSH multiplexing and end-of-job cleanup. The private per-job socket, pinned host key, forced command and per-request application authorization remain necessary. Idle masters add persistent SSH processes; retain the host concurrency cap and the 60-second idle expiry, with explicit cleanup on every job exit.

Validation: 14 focused Python discovery tests and 37 combined Play/Steam discovery/job tests passed. The staged `discovery-rpc-batch-test.php` passed bounded batch validation, known-ID lookup, cursor resume, hash rejection, old-client and Steam compatibility, and absence of duplicated Play package storage. That test shadows operational tables with connection-local temporary fixtures; production data is untouched.

Deployment order: deploy `pipeline-discovery.php` and `pipeline-protocol.php` before the new Python client. Keep the old singular route for existing runners. `jobs.py` must pass `page_stride=WORKERS` to the Play worker constructor; other callers retain the default stride.
