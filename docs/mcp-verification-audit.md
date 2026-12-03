# MCP verification audit — 2026-12-03

Scope: independent read-only MCP 2.1 audit and two targeted fixes. No production deployment or database data changes were performed by this audit.

## Fixed

- Batch lookup now selects and returns canonical `release_basis`, including the explicit `update` fallback. The existing output whitelist alone was insufficient because the SQL projection omitted the column.
- MCP developer lists now call the shared canonical `v2_developer_games` reader for every filter/sort. Removed a redundant MCP-specific implementation.
- Canonical developer newest sorting uses `g.release_ts` for both platforms. This includes explicitly labelled update-date fallbacks; the previous mobile expression considered only store/first-build dates. The site and MCP therefore share corrected ordering and date provenance.

Files: `host/site/mcp-catalog-tools.php`, `host/developer.php`, `host/mcp-catalog-batch-test.php`, `host/developer-release-order-test.php`.

## Verification

- 11 Python MCP protocol/contract tests passed.
- PHP analytics, discovery, candidate-pool and batch suites passed, including zero/missing readings, history baselines/corrections/gaps/source changes, bounded candidates and truthful coverage, explicit missing identities, and the 50-ID batch boundary.
- New SQLite fixture executes the canonical developer query with store, update-fallback, first-build and unknown dates. Expected newest order is asserted directly, with unknown last.
- Changed production PHP files pass syntax checks.
- Isolated host stage `/home/syzondmr/catalog-mcp-verify` uses the pipeline-stage canonical modules. Staged copies match local SHA256. Read-only direct dispatch checks passed: batch lookup 4 ms; filtered developer newest 5 ms (8 rows); developer title 4 ms and installs 3 ms (45 rows each); game details 1 ms. These are single checks, not load-test guarantees.
- Current saved Lumirox record still reports `unknown` release basis; fallback ingestion has not been demonstrated by this audit. Steam 570 reports `store`. Synthetic fallback behavior is covered by the SQL fixture.

## Security and bounds reviewed

- OAuth implementation was not changed. Existing bearer validation checks token form/hash, access-token kind, expiry/consumption, grant revocation/expiry and active license/session/device state. Supported scope remains `catalog:read`.
- Tool schemas explicitly mark read-only access; public discovery/schema/prompt paths do not require loading the catalog database. Tool calls require authentication before data access.
- SQL values use bound parameters. Text candidate selection is bounded to at most 1,000 indexed plus 1,000 pending candidates before deduplication; response coverage explains filtering/ranking within that pool. Saved descriptions are identified as untrusted text.
- Request body/output/rate/SQL-statement limits exist. Analytics snapshot reads use the shared transaction wrapper.

## Remaining limits

- Empty-query searches use exhaustive canonical catalog semantics. A read-only live Android title sort returned 100 rows in 361 ms, but Android lowest-rating sorting exceeded a temporary two-second SQL cap (2.45 seconds overall). Bounded result size does not guarantee cheap filtering/sorting. This requires query-plan/index work in the owning browse layer; the audit did not silently truncate results.
- The SQL timeout applies per statement, not to the entire request.
- Actual external OAuth authorization/bearer exchange and concurrent-user load were not exercised; protocol tests use test authentication. Do not infer production throughput or complete authentication certification from these checks.
- Freshness reporting currently covers scan/discovery/rankings and does not describe the newly added Steam ownership lane.
