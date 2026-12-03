# MCP analytics tools

`host/site/mcp-analytics-tools.php` exports `mcp_analytics_tool_definitions()` and `mcp_analytics_call_tool(name, arguments)`. Core supplies `mcp_home()` (account home) and `mcp_db()` (canonical PDO). Definitions never connect to the database.

- `game_history`: saved dated cumulative observations, 2–365 days; metric `auto` selects Android installs or Steam reviews. Explicit `installs` supports Steam ownership estimates. Actual source timestamps, gaps, baseline, corrections and missing data are retained. Existing Android callers retain `total_installs` alongside generic `total`.
- `compare_games`: 1–8 package IDs, canonical card metrics and history summaries; no full descriptions/media, per-game unknown-ID errors. Auto metrics differ across platforms and are labeled.
- `steam_rankings`: wishlists, new releases or top sellers; keyset pagination via `after_position`, 1–100 results. Source ranks may have gaps. Current snapshot only, no claimed sales counts or rank history.
- `game_market_ratings`: existing canonical saved country ratings reader; no upstream refresh.

All tool calls use a repeatable-read transaction, prepared exact-ID queries and existing canonical readers. History readers independently cap queries at 4096 records per game. Only observations within the requested window return. A first sample is never zero daily growth; zero cumulative samples remain zero. Changes across decreases or review-source switches are unavailable and start a new baseline. Whole-window growth is withheld if either occurs. Install source changes are not recorded per sample, so the response discloses that limit.

Deployment prerequisite: parent pipeline's `review-history.php` and `review_samples` schema must be installed in `catalog-migration`. Do not expose Steam history without this dependency. No provider jobs, indexing, writes, legacy storage, or Trends snapshots are called.

Validation: `php host/mcp-analytics-test.php` covers zero/missing, baseline, real gaps, corrections, source changes, date window and argument bounds. Read-only host smoke verified all four tools against canonical data and staged review reader: ranking pages ~0.7–1.3 ms, installs ~2.7 ms, reviews ~7.2 ms, 3-game comparison ~3.6 ms, country ratings ~2.8 ms. These are database/tool measurements, not end-to-end network benchmarks. Steam samples were absent during this smoke, correctly reported as missing; populated review/correction behavior is covered by deterministic tests.

## Single-game research report (expansion)

`game_research_report(package, days=30, metric=auto, stale_after_days=7)` combines the canonical detail card/description, observed history summary and last actual sample, up to three current Steam positions or saved Android country ratings, capped saved-media counts, and evidence diagnostics. Freshness thresholds are explicit user-adjustable ages, not invented quality scores. Diagnostics distinguish removed listings, unknown rating count versus zero, missing/future/old timestamps, missing or baseline-only history, corrections/source changes, gaps, partial window coverage, estimated metrics and release-date proxies.

The entire report runs within the analytics dispatcher's existing repeatable-read transaction. It performs only exact-game indexed reads: detail and metrics lookups, bounded history (4096 maximum), three ranking rows or country observations, and at most 1001 media rows to count up to 1000 with a truncation flag. Descriptions remain capped at 16,000 characters. No external requests, writes, indexing, predictions or revenue estimates. Full history points are omitted; `game_history` supplies them separately.

Staged read-only smoke on actual host database: Candy Crush report 6.03ms / 7,795 bytes, Dota 2 report 2.81ms / 5,226 bytes. Steam missing history is explicitly diagnosed rather than filled. Deterministic tests additionally verify removed/release-proxy diagnostics, zero-count preservation, timestamp thresholds and source-change evidence. These are server tool timings, not network latency guarantees.
