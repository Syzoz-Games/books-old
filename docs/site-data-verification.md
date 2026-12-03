# Site data verification — 2026-12-03

Scope: bounded read-only checks while the new Google Play pipeline was writing. No production mutation, schema change, deployment, or pipeline control action by this audit.

## Verified sample

Ran the existing `site-consistency-audit.php` against the live `/home/syzondmr/catalog-migration` readers. The sample covered 28 games and 420 comparisons of canonical card/detail fields (title, developer, ratings/count/source/time, installs/source/time, release date, first build/catalog date, availability and artwork). All comparisons matched. Returned screenshot lists were deduplicated, and this sample contained no physical media duplicate warnings. `catalog_cards` and `catalog_games` are views, not duplicate physical catalog tables.

The sample did not include removed games with retained ratings or zero-review rows. Those cases are therefore not live-sample proof. A separate query bounded to the newest 256 IDs also did not find a zero-review/non-live row. Existing synthetic chart tests verify zero counts, null/missing distinctions, source changes, revised totals, sparse ranges and canonical detail values.

## Fixed display bugs

1. The mobile detail model used screenshot array length to choose between Play and APK media. An explicitly empty current Play screenshot collection therefore resurrected obsolete APK screenshots. It now uses a present array, including an empty one; missing or null Play media may still use APK fallback.
2. Older mobile records used nested APK commerce directly while newer listing-only records used the canonical top-level fields. This could hide updated canonical ADS/IAP/free values in the popup. All platforms now use present canonical fields first, retaining explicit false and explicit null; old payloads without those fields keep their compatibility fallback.
3. IAP unknown was described as “No in-app purchases reported.” Tooltip and accessible label now distinguish true, false and unknown.

Files: `host/site/game-details.js`, `test_site_detail_data.cjs`.

## Validation

- `node --check host/site/game-details.js`
- `node test_site_detail_data.cjs`: canonical true/false/null precedence, legacy payload compatibility, empty/missing/null/new screenshot collections, Steam unknown and mobile IAP availability passed.
- `node test_chart_reviews.cjs`: existing review/install series and detail model regressions passed.

## Remaining limitation

The current database reader emits an empty Play screenshot array whenever a Play row exists. It does not expose a separate per-field “never observed” marker, so historical absence cannot always be distinguished from a verified empty collection at the storage boundary. This change preserves the current API contract and does not introduce a new authoritative field or alter writers. It fixes stale fallback where the API explicitly supplies an empty array.

No whole-database correctness claim is made from the bounded sample. Deployment remains the parent agent’s responsibility.
