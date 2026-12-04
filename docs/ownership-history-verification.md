> Retired on 2026-12-04 at the user’s request. SteamSpy collection is no longer part of the GitHub catalog workflow or its completion requirements. Previously saved estimates and history remain stored. The notes below describe the retired implementation.

# Ownership and review-history verification

Candidate changes, not deployed by this verification agent.

## Defects fixed

- Daily ownership reuse now requires zero invalid source rows and uses the earliest observed page time. A long/resumed run cannot treat its oldest pages as fresh merely because completion was recent.
- Every submitted page must match its host-issued source reservation timestamp. An exact committed replay is still acknowledged before checking the consumed reservation.
- A short nonempty page continues to the next page. The client requires two uninterrupted empty reads for the final page; an intervening fetch/parse failure resets that confirmation.
- Repeated consecutive page identities are rejected before writes. Numeric aliases such as `10` and `010` cannot duplicate one AppID in an input page.
- A page containing no valid estimates does not advance the cursor. Individual malformed estimates remain audited and preserve saved data; a partially invalid run is not reused for24hours.
- At the exact deadline margin, the worker exits instead of spinning with zero-duration sleeps. Retry logs contain the exception class and page, not private data.
- Review retention keeps exactly90 daily calendar days, followed by the latest actual sample from each older UTC week; the previous cutoff kept91.

## Validation

- `python -m unittest test_pipeline_steam_owners`:11tests pass.
- Remote `pipeline-owners-isolated-test.php`: pass. Connection-local temporary operational tables shadow real owner tables; canonical game/history fixture updates are rolled back. Covers rate limiting, reservation binding, canonical zero estimate, unchanged review ratings, exact/conflicting replay, short-page continuation, repeated-page rejection, invalid/stale daily-cache avoidance and fresh daily reuse.
- Remote `review-history-retention-test.php`: pass. All sample mutations are rolled back. Covers zero/replay, stale/conflicting same-day values,90 daily days, independent ISO-week retention expectation and chronological reads.
- PHP syntax checks passed. No provider bulk requests were made during this audit.

## Deployment dependency and limits

`pipeline-owners-schema.sql` adds `first_observed_at`, `reserved_at`, and `last_identity_hash` to existing operational rows. Apply it before deploying the updated owner controller. The isolated test does not install those production columns.

The upstream bulk API offers paginated current data, not a frozen snapshot. Source reordering across page boundaries can still cause overlap or an omitted identity in one pass; repeated daily collection corrects later observations. This work does not claim every ownership estimate is current or that source outages disappear. Missing/malformed estimates do not become zero and SteamSpy ratings never replace the canonical Steam review observation.
