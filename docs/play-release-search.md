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
