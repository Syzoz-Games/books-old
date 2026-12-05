# MCP research expansion 2.2

The existing `/chart/mcp.php` endpoint gains 13 read-only tools (29 total) and 11 additional `search_games` filters. Existing OAuth, license limits, bounded request/output sizes, canonical readers and pipeline scheduling are preserved.

## Tools

| Tool | Purpose and evidence boundary |
| --- | --- |
| `research_guide` | Discover workflows, example arguments, filters and unsupported capabilities. |
| `top_rated_games` | Highest canonical score after a minimum rating-count threshold (default 1,000); separate Android/Steam. Threshold is not a confidence interval. |
| `country_rankings` | Rank saved numeric country scores, with per-score timestamps. Newest valid US evidence wins; regional wins ties. Country counts remain unknown. |
| `release_date_evidence` | Chosen date, basis, source, underlying dates, AppStoreSpy outcome and regional-search state. Inferred legacy provenance is explicitly identified. |
| `collection_diagnostics` | Per-game metric timestamps, sanitized retained issue and independent release-source retries. No logs, secrets, payloads or worker credentials. |
| `game_monetization` | Saved free/paid, display price, ads, IAP and IAP range. Unknown declarations remain unknown; no revenue estimates. |
| `developer_overview` | Exact saved-name developer catalog count plus up to 100 most-installed examples and coverage-aware sample statistics. |
| `category_profile` | Catalog count plus a deliberately popular sample of up to 100 most-rated nonremoved games. Medians and coverage describe that sample only. |
| `compare_categories` | Two to four category profiles on the same platform using the same selection rule. |
| `breakout_candidates` | Inspect 100 seven-day growth leaders; compare overlapping short/long rates, require coverage and fresh aligned endpoints, then rank the qualifying sample. |
| `growth_acceleration` | Actual adjacent-window observations; suppress acceleration for sparse, stale, corrected or source-switched evidence. A zero previous rate has no defined ratio. |
| `launch_cohort_report` | Explicit 1–12 identities, reported dates, ages, fallback exclusions and current lifetime metrics. Does not claim first-N-day performance. |
| `watchlist_report` | On-demand evaluation of 1–12 explicit identities, with history and freshness diagnostics. No persistence, scheduler or notifications. |

Existing `search_games(sort="rating_count_desc")` remains **most rated by count**. `rating_desc` sorts by score. `countries` selects saved numeric-rating coverage, not store availability; it does not change canonical sort metrics. Use `country_rankings` to sort by the selected country's score.

## Search filters

- `min_installs`, `max_installs`
- `min_rating`, `max_rating` (0–5 canonical scale)
- `min_rating_count`, `max_rating_count`
- `is_free`, `has_ads`, `has_iap` (strict booleans; unknown does not match either)
- `release_basis`: store, first_build, catalog, unknown, update, recorded
- `metrics_within_days`: 1–365; requires a saved metrics timestamp within the interval, excluding future timestamps

All predicates apply **before pagination**. Bounds are inclusive. Reversed numeric bounds fail explicitly. Empty-query search counts the full matching saved catalog; literal searches retain the existing 2,000-ID maximum candidate-pool boundary and disclose coverage. Numeric predicates never coerce unknown metrics to zero. These are MCP-only callbacks over existing canonical browsing; website browse behavior is unchanged.

Example:

```json
{
  "name": "search_games",
  "arguments": {
    "platform": "android",
    "sort": "rating_count_desc",
    "is_free": true,
    "has_ads": true,
    "min_installs": 100000,
    "min_rating": 4,
    "min_rating_count": 1000
  }
}
```

## Query and safety boundaries

No schema migration or new catalog writes are needed. Queries reuse existing primary-key, metric, category, developer, growth and country indexes. The existing eight-second per-SQL-statement timeout remains; filtered counts are not constant-time operations. Multi-read research reports use the canonical consistent-read transaction helper. Lookup descriptions are omitted from compact reports; output still has the endpoint's 2 MiB cap.

AppStoreSpy date claims distinguish third-party reported dates from independently verified original worldwide releases. Retained observation issues do not prove removal, and completed regional searches do not prove the preferred source succeeded. Country scores do not prove regional listing availability. `availability=live` inherits the existing nonremoved semantics, including unknown availability; profiles disclose this.

Scheduled alerts, persistent watchlists, historical ranking movement and verified semantic similarity require additional storage/collection work and are explicitly listed as unsupported in `research_guide`. No fabricated tools advertise these capabilities.

## Validation

- 13 HTTP/data contract tests: unauthenticated challenge, rate-limit boundary, invalid schemas, read-only public definitions, new tool discovery, numeric/boolean validation and existing data semantics.
- `host/mcp-research-test.php`: country precedence/pagination, provenance and fallback separation, independent pending preferred-source check, sanitized diagnostics, zero/null/false semantics, cohort exclusions, SQL binding, sample medians, observed acceleration, corrections, source changes and zero database mutations.
- Existing analytics, discovery, country-filter, catalog-batch and bounded-pool module tests passed.
- Staged read-only smoke executed all 13 new tools against real canonical data. Representative server-side durations: exact-game reports 2–17 ms, developer overview 18 ms, BR country ranking 22 ms, US ranking 376 ms, top-rated 673 ms, advanced filtered search 2.14 s, category comparison 3.65 s. These are individual observations, not load or network latency guarantees.
- Robo Defense FREE correctly returned `2017-08-22`, `source=appstorespy`, successful preferred-source evidence and separately completed regional-search state.

## Deployment

Deploy the new research helper/modules before existing catalog/discovery modules and the registry. Install dependencies before switching the endpoint. Prerequisites include the already-installed `play_release_sources`, `play_appstorespy_checks`, `play_release_search`, `pipeline_observation_issues` tables and commerce `iap_range` column. Back up existing MCP files outside the public web root. Publish only MCP files; unrelated website design work is not part of this release.

The public `tools/list` schema is authoritative. Existing clients can cache an older connector schema (including missing `countries` arguments); refresh/reconnect the connector to discover new tools and filters. Server deployment cannot rewrite the client session's cached tool registry.

### Production verification — 2026-12-05

Published eight MCP PHP files, dependency-first, with per-file byte verification. Previous files and the deployment manifest are saved outside the web root at `/home/syzondmr/catalog-mcp-release/research-v2.2-1796480926`.

Live HTTP initialization reports **2.2.0** and `tools/list` returns **29 tools**, including numeric filters and country arguments. An unauthenticated call to a new tool still receives the existing OAuth challenge. The existing authenticated Trends connector successfully read the expanded live capabilities. Direct live canonical dispatch verified release provenance, top-rated results and watchlist reports; this is separate from a new-client authenticated call to the newly discovered tool names, which requires client schema refresh.

Additional live-data assertions passed across Android and Steam, combined numeric/boolean filters, literal searches, country filtering, growth/release-basis filtering, freshness, and disjoint first/second pages with consistent counts. The BR-plus-minimum-count query returned 234 matching saved games rather than the unrelated global total. No provider workflow or scheduler configuration was changed.
