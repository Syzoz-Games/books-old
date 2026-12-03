# Site consistency audit — 2026-12-03

Read-only checks against the live MariaDB readers sampled28games and compared420 canonical fields between `catalog_cards` and `v2_detail`: title/developer, ratings/count/source/time, installs/source/time, release/date flags, availability and images. All matched. This bounded sample is not a whole-catalog certification; no removed games or recorded zero-review examples happened to be selected, so the sample does not prove those cases.

`catalog_cards` and `catalog_games` are SQL views over the same games/details/metrics/commerce rows. Their shared columns are not duplicate physical storage. In the examined game_details/store_details/game_metrics/play_details tables, the sole description field is game_details.description; authoritative current ratings/install fields are in game_metrics.

## Confirmed bugs and candidate fixes

1. Normal card-metrics reads loaded full details once per incomplete game and returned a refresh queue; old clients then requested provider refreshes just from browsing. `host/catalog-dispatch.php` now keeps card-metrics saved-data-only, skips full-detail fanout, returns `refresh_supported=false`, and accepts legacy `refresh=1` as the same saved-data read. Explicit detail/version refresh remains unchanged. The bounded three-package read-dispatch query is unchanged.
2. Duplicate Play screenshot URLs exist in saved media: `zx.examplse.jwse` (6rows,3uniqueURLs), `zx.keepergame` (18rows,12uniqueURLs). `host/mobile-read.php` and `host/store-read.php` now deduplicate screenshot URLs in source order. No database rows were deleted and no distinct trailer properties were removed. Root writer audit should address incoming duplicated media separately.

## Validation

- PHP lint passed for all three candidate readers/dispatcher.
- `php host/card-metrics-dispatch-test.php`: confirms no full-detail/provider module loads, saved null/zero preservation, and legacy refresh compatibility.
- `php host/site-consistency-audit.php /home/syzondmr/catalog-pipeline-stage`:28games/420comparisons; no output mismatches or duplicate rendered screenshots; two existing storage warnings remain.
- Staged real three-package card-metrics calls took9.26ms (first) and1.55ms (warm legacy refresh=1); both returned empty refresh queues and false refresh_supported.

No production files, database rows, schemas, or collectors changed during this audit. Candidate files copied to catalog-pipeline-stage only. No detail-read.php change was necessary.
