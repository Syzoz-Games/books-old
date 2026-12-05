# Catalog MCP v2

The endpoint remains `/chart/mcp.php` and retains existing license OAuth, token expiry/revocation checks, origin allowlist and 60 calls/minute limit. Public initialization and tool schemas do not open the catalog database. Tool calls use canonical MariaDB readers; they do not invoke lifecycle gates, collectors, store refreshes, Trends or indexing.

## Read tools

- `catalog_overview`: supported platforms, category IDs and saved-data capabilities.
- `search_games`: canonical paginated search, including most-rated count, live/removed, engine and date filters.
- `game_details`: canonical identity, metrics and saved description (16,000-character cap).
- `developer_games`: saved developer catalog; matching names are not verified company identities.
- `game_media`, `game_versions`: independently paginated saved assets and version observations.
- `game_history`: actual dated Android install or Steam review observations. Steam ownership estimates remain explicitly selectable as installs.
- `compare_games`: up to eight games with source-aware history summaries.
- `steam_rankings`: source-position cursor pagination over current rankings; positions are not sales/wishlist counts.
- `game_market_ratings`: saved Google Play country observations.
- `trend_candidates`: precomputed growth/current rankings only, independent of disabled Trends grouping.
- `filter_options`: paginated category/engine dictionaries.
- `catalog_freshness`: bounded collection/indexing status without tokens or private paths.

Unknown values remain null; observed zero remains zero. History baselines, gaps, downward corrections and source changes do not fabricate daily growth. Text returned by the catalog is untrusted data.

## Deployment

Deploy all six `host/site/mcp*.php` files to `public_html/chart`, installing dependencies before switching `mcp.php`. Deploy `host/review-history.php` to `catalog-migration`; `review_samples` must exist. Existing canonical `browse.php`, `title-page.php`, `bootstrap.php`, `history-read.php`, `developer.php`, `filter-options.php`, `transactions.php` and `market-read.php` remain dependencies. Freshness additionally requires installed `pipeline_*` operational tables. Existing OAuth files and account databases stay unchanged.

`mcp-common.php` sets an eight-second **session-only** SQL statement bound. HTTP execution budget is 25 seconds; requests are capped at 16 KiB and serialized data at 2 MiB. Search uses existing canonical pagination and index helpers. It can still perform matching-count queries; output pagination does not imply constant database work for every filter. No raw SQL, arbitrary table names, arbitrary external URLs, or write operations are exposed.

## Validation

`python3 -m unittest test_mcp_contract -v`, `php host/mcp-analytics-test.php`, and `php host/mcp-discovery-test.php` cover protocol, public schemas without DB access, auth challenge/rate-limit boundary, strict arguments, null/zero preservation and history semantics. Tests use fake auth rather than real private credentials.

An integrated read-only smoke of all 13 tools against staged canonical readers passed on 2026-12-03. Representative results: title search 384 ms (100 rows), details 1.2 ms, developer 84 ms, history/compare 2–4 ms, rankings 1.8 ms, and precomputed Android growth candidates 1.76 seconds. These are single-request observations, not concurrent-load guarantees. No production endpoint was changed during this validation.

## Production rollout

2026-12-03: deployed the five MCP PHP files and canonical review-history dependency. Live HTTP initialize reports2.0.0; tools/list returns13tools; unauthenticated tools/call retains the OAuth challenge. All13tool handlers passed read-only smoke against live canonical readers (titlepage~372ms). No collectors or indexing were launched. A real external authenticated bearer call remains untested; existing OAuth implementation is unchanged. Backup endpoint is outsidewebroot in catalog-mcp-release.

## Version 2.1 expansion (staged)

- `batch_game_lookup`: one bounded query for up to 50 unique identities, with explicit missing results and input ordering; no descriptions or history payloads.
- `game_research_report`: one consistent evidence report with canonical metadata, actual history coverage, current ranking or market-rating evidence, bounded media counts and explainable freshness/data-quality diagnostics.
- `competitor_candidates`: related candidates from explicit literal search and saved filters; matching is not proof of shared gameplay. Coverage is reported rather than implying a complete market census.
- Public `prompts/list` and `prompts/get` expose `inspect_saved_game` and `research_saved_niche` as user-selected research guidance. They do not fetch catalog data or run tools. Prompt arguments are bounded strings and validated before rendering. These follow the [MCP prompts protocol](https://modelcontextprotocol.io/specification/2025-11-25/server/prompts).

Nonempty MCP catalog search now uses a bounded candidate pool instead of populating an arbitrarily large temporary table. This intentionally trades exhaustive broad-query coverage for bounded work; coverage/truncation metadata must be retained by consumers. Developer text searches stay within the exact saved developer/platform subset. The website's own readers are unchanged.

Version 2.1 integrated stage validation passed all 16 tools against live canonical readers on 2026-12-03, plus 11 HTTP/data contract tests and module fixtures. Broad literal `game` search with most-rated sorting returned 100 records in 31 ms with `complete_for_saved_literal_query=false`; competitor candidates took 70 ms, batch lookup 3.7 ms, and a game research report 4 ms. Candidate SQL plans use a primary-key range (at most 2,000 IDs) and single-row metric joins. The pool is at most 1,000 indexed matches plus 1,000 pending edits; filters run after pool retrieval, and broad queries explicitly report incomplete coverage. Narrow the literal query to improve coverage; changing only category or platform cannot recover omitted candidate IDs. Read-only SQLite candidate tests cover deterministic ordering, pending-only edits, deduplication, boundaries, truncation and an unready index.

2026-12-03 secondrelease: MCP2.1 deployed with16toolsand2prompts. Live endpoint advertisedcorrectcounts; all16canonicaltoolhandler readsmokepassed. Keywordsearch~39ms and competitorsearch~51ms inobservedsamples, withboundedcandidatecoverageexplicitlyreported. Firstpagetitle~444ms. OAuthimplementationunchanged; unauthenticatedchallengeverifiedinfirstrelease. Sixsupport/endpointfilesdeployedmodulesfirst.

## Version 2.2 research expansion

See [MCP research 2.2](mcp-research-v2.2.md) for 13 new tools, numeric/monetization filters, source diagnostics, coverage rules, validation and deployment. The server exposes 29 tools; refresh cached client tool schemas after deployment.
