Google Play release-date fallback
=================================

The ordinary Google Play jobs perform the regional search. No additional
workflow or runner is started. Only lane zero of each existing worker performs
this work, using the job's serialized host client. The other lanes retain their
existing discovery and refresh work.

The source list is Google's published distribution table, version 2026/01,
published September 28, 2026 and read December 4, 2026:
https://play.google.com/supported-locations/?hl=en
`host/play-release-regions.json` contains all 225 explicitly listed countries
and regions, including the list under “Rest of the world”. US, GB, BR, IN, ID,
JP, KR and DE are checked first; the remaining entries are alphabetical.

The existing quick storefront comparison continues to preserve the earliest
confirmed Play date. Accepted live worker observations with no confirmed date
enqueue a general search. Search results contain release dates only; they do
not change ratings, price, availability or install history.

The host stores the next region per game and listing update revision. Each
request handles up to 50 games and commits progress across at most eight
regions. A found date stops the search for that game. Exact submission replays
return their saved receipt. A changed listing update or country-list version
invalidates old progress; completed empty searches are refreshed after 30 days.

Only a verified empty release projection or an explicit regional RPC not-found
counts as an absent date. Missing replies, malformed data, HTTP errors and
timeouts do not. After three failed reads, the saved region remains pending
for the next normal cycle; no fallback date is selected for that game. The
stage exposes `release_search_pending` and `release_search_due`, and cannot
finish while due checks have not been attempted. Late discovery enqueues are
also checked by the host finalizer, so an early worker exit cannot silently
drop them.

While this search is pending, the displayed release basis is unknown. The
earliest chart observation and update date remain stored. Only after every
listed region has been checked without a date does resolution select the
earliest chart observation, then the update date if no chart observation exists.

Validation: recorded Google Play response fixtures and worker deadline tests;
isolated MySQL transaction tests for date precedence, persisted progress,
timeouts, stale listing revisions, ownership, exact replay, and preserved chart
history. These tests do not establish live collection of all 225 regions.

Deployment order: create the two tables in play-release-search-schema.sql;
install the region list and search helper; then deploy the policy, writer,
protocol, routing and cycle status files. GitHub must receive the corresponding
Python worker before the next normal Google Play turn. Do not dispatch Google
Play while Steam is active; the account has a 60-job limit.

December 4, cycle 48 scheduling correction
-----------------------------------------
Run 47412366371 had 60 running jobs at 50 lanes each, but zero regional
receipts after 33 minutes (1,827 due searches). The live worker 0 log showed
release_search_pending with CheckpointCapacityBusy: the request expired in
the local checkpoint queue. Bulk saves continued and the host drainer had
zero retry errors; the durable queue was at its 2,000-entry high-water mark.

SerializedRPC now gives waiting release-current/release-submit requests a
turn between ordinary FIFO requests. This retains one host connection per
job, FIFO order within each class, and a bulk turn between regional turns.
It does not raise the host connection limit or remove queue backpressure.
Queue high water now returns the existing explicit capacity-wait response,
so normal load control is not reported as an unresolved application error.
Unexpected lane exceptions are logged immediately, while other lanes finish.

Validation: the new 49-bulk/3-regional contention regression fails against
the previous implementation and passes with the correction; peak host calls
remains one and ordinary work retains FIFO order. 56 Python tests passed.
The isolated database backpressure test verified typed capacity refusal,
no false acknowledgement, recovery, exact accepted replay and bounded
cleanup, with all writes rolled back. Live resumption remains to be checked.

The same investigation also found the direct cause of zero saved receipts:
production logged Error at play-release-search.php:63. A fresh PHP request
loads pipeline-protocol.php but has not loaded the full Play writer. Both
v2_update_play_metrics and v2_resolve_play_release were therefore undefined.
The original integration test seeded through the full writer, masking this
missing dependency. The standalone submit path now loads both dependencies.

New play-release-request-test.php starts from the protocol entry point and
seeds fixtures using SQL, with a separate PHP process per case. On the prior
code, found-date submissions fail with undefined v2_update_play_metrics,
and progress-only submissions fail with undefined v2_resolve_play_release.
After the fix, found, progress, exhausted and unavailable cases all pass,
including exact replay and preservation of unrelated metrics. All test writes
roll back in syzondmr_capacity_test. The existing 225-region integration test
also passes. Run 47412366371 was cancelled at 20:30:06 UTC so the normal host
controller can resume cycle 48 from saved checkpoints on the corrected code.

Live verification: the normal controller resumed cycle 48 as run 47420135589
on a014b94, after the previous run became terminal. All 60 worker jobs were
active with no failed jobs. At 20:41 UTC, production had 38 committed regional
receipts, 1,485 distinct games with saved regional progress across 25 worker
slots, and two confirmed dates. There were no new endpoint errors after the
restart and the host drainer reported zero retry errors. The cycle remains
in progress; this verifies regional saves, not full catalog completion.
The snapshot is benchmarks/play-release-recovery-2026-12-04.json.

Independent saved-date verification at 21:01 UTC:
Three production dates found beyond the first eight countries were fetched again
from their actual discovery countries: Belarus (region 40), and two from Bermuda
(region 32). All three release timestamps exactly matched the canonical database.
Evidence: benchmarks/play-regional-dates-confirmation-2026-12-04.json. This is a
bounded data verification; cycle 48 remains in progress. The server was saving
488 batches per five minutes with no drainer retries, while its bounded backlog
was full at 2,000 batches. More producer lanes would add waiting at this point.

Minecraft Trial end-to-end confirmation at 21:35 UTC:
The live release-only probe found 1541107768 (2018-11-01) in Brazil after US
and GB returned no release date. Normal cycle 48 worker batch 56196 already
contained that exact date in durable queue item 14166. The ordinary saver
committed it at 1796420108; no manual game write or extra GitHub job was used.
Both catalog_cards and v2_detail then returned release_basis=store and the
same confirmed timestamp. Its old first-seen fallback is replaced. Evidence
is in play-release-recovery-2026-12-04.json under minecraft_end_to_end.
The current Google manifest still matches the pinned December 3 snapshot.
Squishy Sort Shop parses correctly as GAME_CASUAL in a direct provider read;
its inclusion in that sitemap snapshot remains under investigation.
