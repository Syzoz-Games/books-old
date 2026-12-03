# Catalog pricing query performance

2026-12-03. Read-only live measurements and connection-local temporary-table verification. No production deployment or persistent schema changes.

## Finding

Broad Mobile `top_free` and `top_paid` perform two expensive operations: count games before testing known pricing, then sort the entire eligible metric set. Live `EXPLAIN` showed approximately 1.47 million game rows feeding commerce primary-key lookups for the count, and approximately 1.48 million metric rows with a temporary table/filesort for the ranked page. Most imported rows currently have unknown pricing.

The baseline Mobile `top_free` count and page each exceeded a 2-second statement budget. For `top_paid`, both count and page independently exceeded a later 4-second budget. These are bounded observation timeouts, not assertions that production has those limits.

## Change

- Reuse `v2_metric_page()`'s existing indexed boundary selection for broad Mobile pricing lists. Add a whitelisted release-date/package tie order, preserving exact existing null placement and ranking semantics.
- Test `game_commerce.is_free` before game lookups for the corresponding exact counts. This remains the same inner join and predicate set, with a different join order.
- Keep category/search/engine/date filters, availability-specific pricing lists, Windows pricing lists and 30-day `new_free`/`new_paid` on their current paths. These can benefit from selective game indexes; a global metric walk is not assumed faster for them.
- No new tables, indexes, materialized copies, approximate counts, cached totals or full-catalog application loads.

Files: `host/browse.php`, `host/metric-page.php` (previously host-only baseline now tracked candidate), `host/pricing-page-test.php`.

## Verification

`pricing-page-test.php` passed **96 cases** using connection-local InnoDB temporary tables. Cases cover free/paid/unknown pricing, all/Mobile/Windows, live/removed, offset 0/75/100/300/1000, repeated install values, null installs and release dates, deterministic package ties, and unchanged default installs/review-count callers. Persistent catalog tables were not changed.

Live bounded measurements (single samples, changing catalog and cache state; not a load test):

| Operation | Observed time |
|---|---:|
| Original Mobile top-free count | >2,000 ms (budget exceeded) |
| Original Mobile top-free ranked page | >2,000 ms (budget exceeded) |
| Candidate top-free ranked page | 19 ms |
| Original Mobile top-paid count | >4,000 ms (budget exceeded) |
| Original Mobile top-paid ranked page | >4,000 ms (budget exceeded) |
| Candidate top-paid ranked page | 2,440 ms in an earlier sample |
| Candidate commerce-first count, free | 1,602 ms |
| Candidate commerce-first count, paid | 504 ms |
| Candidate complete top-free response, 100 cards | 1,677 ms |
| Candidate complete top-paid response, 100 cards | 1,966 ms |

The full staged responses used a 3-second per-statement cap and returned 100 cards with exact totals. The paid full-response sample was faster than the earlier page-only sample; cache state and concurrent catalog work vary. Do not sum unrelated samples or promise those timings under load.

## Remaining limitation

Exact broad pricing counts still scan `game_commerce` because it currently has only its primary key. This change removes redundant game lookups and the large ranked-page sort, but does not make every query instant. A future measured index or transactionally maintained aggregate design needs separate review; no DDL or count-cache shortcut was added here.
