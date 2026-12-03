# Site latency audit — 2026-12-03

Read-only samples taken while the new Google Play pipeline was writing. No production schema changes, deployment, provider refreshes, or catalog writes performed by this agent. SQL statements were capped at two seconds; at most 100 cards returned.

## Observed baseline

| Request | Observed total |
| --- | ---: |
| Mobile title, first page | 657 ms |
| Mobile new releases | 1,034 ms |
| Mobile title, page 100 | 665 ms |
| Steam sales | 398 ms |
| Exact Steam developer plus search | 3.6 ms |
| Mobile lowest rating | 2,404 ms; ranking statement exceeded two-second cap |

These are single observations under active collection, not sustained-load guarantees. Counts changed slightly between separate requests because discovery was actively inserting games.

## Candidate fix

`host/rating-page.php` uses the existing `highest_rating(rating,game_id)` index to find the rating bands intersecting the requested page, then applies the exact existing installs/package tie order only inside those bands. Missing ratings remain last. Null-rating pages reuse the existing indexed install pager. No extra index, cached authoritative fields, approximation, or result truncation.

`host/browse.php` uses this helper only for ordinary unfiltered rating-ascending/descending browsing, including platform and availability. Search/category/engine/date filters and custom callback queries retain their existing paths. MCP callback semantics and query plans remain unchanged; MCP broad lowest-rating performance is a separate remaining issue.

PDO can stringify floating-point parameters at PHP's default precision, dropping boundary rows for high-precision DOUBLE values. Boundaries use 17-digit round-trip formatting; the regression fixture specifically exercises this case.

## Candidate timings

| Request | Observed total |
| --- | ---: |
| Mobile lowest rating | 857 ms |
| Mobile highest rating | 1,609 ms |
| Steam lowest rating | 233 ms |
| Removed Mobile lowest rating | 685 ms |
| Mobile lowest rating, page 100 | 1,021 ms |

## Validation and deployment dependencies

`host/rating-page-test.php` uses connection-local TEMPORARY tables, never modifies saved game rows, and compares the actual helper with the original full sort over 90 combinations: both directions, three platforms, three availability modes, five offsets, nulls, ties, zero installs, and high-precision DOUBLE ratings. All passed. Temporary fixture tables disappear with the connection.

For read-only live timings: `php rating-page-test.php timing` from `/home/syzondmr/catalog-latency-verify` (candidate copies only). Reference runtime dependency is `/home/syzondmr/catalog-migration/browse.php`.

Deploy new `rating-page.php` before changed `browse.php`. Existing `metric-page.php` stays unchanged. Agent did not deploy either file.
