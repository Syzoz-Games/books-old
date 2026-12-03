# Regional rating ownership and bounded refresh

## Verified current behavior

The canonical card/detail score is `game_metrics.rating` with `rating_source='google_play'` and `rating_scope='US'`. Country comparison is separate: `game_market_ratings` contains scores from six storefronts (US, GB, DE, BR, IN, JP). It is not a global user-weighted average.

Live read-only inventory found 1,682 games with saved country comparisons: 10,092 rows, rather than a comparison for every catalog game. The ratings endpoint refreshes on user intent, not on every card load. It currently fetches six markets concurrently with six-second request limits and a per-game advisory lock. Its cache TTL is six hours for complete scored snapshots and fifteen minutes for partial/stale results.

The main Play worker does not update these saved rows. Seven sampled games had newer canonical US measurements than their saved US comparison row. Ordinary `v2:` generation changes intentionally do not clear all country caches, so a same-tab comparison may retain the older US value for up to six hours.

## Implemented minimal fix, not deployed

- `host/market-rating-projection.php`: projects a newer verified canonical US score into the returned US comparison row. Explicit zero-review/null-score observations clear the displayed US score. Missing observations, old timestamps, APK scores and averages do not replace US data. Non-US rows are unchanged.
- `host/market-read.php`: reads the canonical US measurement in the same snapshot and uses that projection before computing the comparison average.
- `host/site/country-ratings.js`: invalidates only a package's cached comparison when the currently known canonical US timestamp is newer than its cached US row. It does not clear unrelated market caches on every catalog write.
- Node freshness tests and staged PHP projection tests pass. A live read-only check for `com.tencent.igfit` returned canonical US4.543641 at1796319174 rather than the saved US4.5440807 at1796313326. No stored rows were changed.

## Proposed worker refresh contract — requires integration approval

1. Reuse only existing non-US `game_market_ratings` memberships. Do not create a game×all-countries matrix or scan every catalog game. The current maximum candidate population is8,410 rows across five non-US markets; select only expired observations. US remains the canonical Play reading.
2. Claim bounded batches by market code (up to50packages per Play RPC); request only the rating projection plus identity. Reuse validated identity and rating parsing. A missing/failed provider response preserves the row and stays visibly retryable; verified no-rating is an explicit null, not a transport failure.
3. Add a shared partial-row primitive to `market-write.php`, with `(game_id,market_code)` identity and per-row observation clocks. Both the existing on-demand full snapshot and worker partial batch should call it. Reject unsupported market codes, wrong package identities, duplicate rows and stale overwrites.
4. Do not send partial batches to the existing full-snapshot function: it requires exactly six markets and advances `market_rating_state.checked_at` as a whole-comparison attempt. Falsely advancing that clock would make other markets appear checked when they were not.
5. Preserve `market_rating_state.checked_at` as the last full on-demand attempt. To avoid unnecessary on-demand refetch after workers update all requested regions, expose/read per-row freshness rather than assuming that single attempt clock means every region is fresh. A derived `fresh_until` from available per-row timestamps can be returned without storing another authoritative field. Verified no-rating is a valid observation; `market_count` (number of numeric scores) must not be confused with observation completeness.
6. Integrate the bounded due-market queue into the Play stage; publication receipts and visible deferred outcomes must be part of completion. Do not expand every ordinary50-game refresh into six additional per-game requests. Keep on-demand fetch as a fallback for a newly viewed game or an expired region.

No schema or worker changes were made for this proposal. If due-row scans eventually become material, measure first and add an index on existing timestamp/identity columns; no access-tracking fields are needed for the existing saved-membership scope.

## Implemented contract (frozen for review)
- No schema changes. Existing `(game_id, market_code)` membership and `checked_at` are reused.
- Play claim response optionally includes `games[].market_codes`, only saved non-US rows due after 6 hours. Query is restricted to the current claim's ≤50 IDs. Legacy clients may ignore this field.
- Play records optionally contain `market_ratings: [{code, rating, status, checked_at}]`. No US row or new membership is accepted. Legacy submissions without it continue to work.
- Successful records are grouped by country; at most two 10-second attempts per country, with 20 seconds reserved for the receipt. Removed records trigger no regional fetch. Failed or budget-deferred scores are explicitly `unavailable`, preserve stored values and clocks, and are counted in `regional_ratings_deferred` plus a workflow warning.
- `regional_ratings_saved` counts writes; saved rows also increment existing `details_saved` for generation invalidation. Partial worker updates never advance `market_rating_state.checked_at`.
- Shared full/on-demand and partial worker writers compare each row's clock, so late full snapshots cannot overwrite newer worker values. Existing on-demand snapshot TTL behavior stays unchanged; a stale full snapshot may still cause an extra on-demand refresh even after partial workers updated rows.
- Canonical US is projected at read time only when its source/scope/clock prove it newer. The browser invalidates only that package's regional cache when canonical US advances.

Validation: six regional Python tests; worker/parser contract suite; nine JS freshness cases; PHP projection cases; isolated MariaDB TEMPORARY-table tests for stale/full/partial ordering, failures, explicit zero, US protection and membership. Read-only live GB RPC for `com.tencent.igfit` returned a verified score. No production writer deployment performed.

Runtime deployment set: `market-rating-projection.php`, `market-read.php`, `market-row-write.php`, `market-write.php`, `pipeline-claims.php`, `play-catalog-write.php`, site `country-ratings.js`; Python `catalog_pipeline/market_ratings.py` and base `worker.py`. `market-refresh.php` is an unchanged checked-in baseline, not required for this deployment. Deploy host support before new workers.
