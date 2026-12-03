# Steam mutable field coverage audit

Audited 2026-12-03. Local changes only; deployment belongs to the parent task.

| Site data | Source / canonical route | Result |
|---|---|---|
| Name and developer | StoreBrowse basic info → steam.py → steam-catalog-write.php → catalog-record-write.php | Explicit successful observations update existing and new records. |
| Icon and landscape card art | StoreBrowse assets → steam.py → canonical record/detail writers | Fixed preferred card_image remaining stale while only artwork_fallback changed. Verified header now updates both. Missing or malformed artwork does not clear either. |
| Full description, screenshots, trailers | StoreBrowse full description/media → steam-detail-write.php | Existing replacement behavior; omitted collections preserve existing media. Unsupported trailer encoding preserves prior playable streams. |
| Genres and achievements | Shared appdetails response → steam_free.py → steam_enrichment.py → steam-detail-write.php | Fixed missing implementation. Explicit genre lists and achievement totals now reach existing supported columns/facets. Missing/malformed values preserve data; empty list and zero are valid. |
| Categories | Same appdetails response → existing store_category facets | Refresh full verified descriptions instead of just the prior IAP-only detail fallback. |
| Free/paid, price, IAP | StoreBrowse plus shared appdetails free flag → canonical fields | Existing supported fields. Supplemental request is shared, not duplicated. Missing price is not zero. |
| Release and coming soon | StoreBrowse plus shared appdetails release parser → steam-release-write.php | Explicit upcoming/released status; undated upcoming omits timestamp and preserves confirmed prior date. |
| Ratings, review count and daily history | StoreBrowse review summary → Steam update adapter and history receiver | Same canonical rating/count route; zero reviews remain zero. Historical daily observations come from received samples, not invented backfill. |
| Tags | StoreBrowse tag IDs + dictionary → canonical tags facets | Existing supported update path; genres remain separate from tags. |
| Build/version, size, update date | Bounded PICS enrichment → canonical record | Publicly obtainable observations only. Failed or missing build information preserves prior values. |
| Owners and three ranking lists | Existing owner/ranking stages → host metric/ranking writers | Separate observations inside Steam workflow, not fetched again per game. Missing owner coverage/rank membership is not fabricated. |
| Availability | Verified successful eligible StoreBrowse game | Updates live status. A failed regional listing alone is not evidence of global removal or developer banning. |

## Artwork evidence

The site's `host/site/app.js` `cardArtwork` selects `card_image` before `artwork_fallback` for Windows. Read-only database samples for 570, 620 and 1949260 all had both fields set to Steam `header.jpg` URLs. StoreBrowse offers distinct header, main capsule (616×353), small capsule (231×87), and portrait library capsule assets. This change retains the existing landscape-header choice; it does not substitute portrait or low-resolution small capsule artwork. The current provider header path, including revision query string, updates both preferred and fallback fields.

## Live source validation

A fresh read-only Portal 2 (620) appdetails response returned verified identity/type, paid/released state, Apr 18 2011 release, genres Action and Adventure, 51 achievements, and full categories. The updated parser validated and emitted these from one request. Existing canonical writer supports all three fields and card_image without schema changes (confirmed with writer owner).

Supplemental fetching now considers every valid record, including those already carrying free/release flags, because genres and achievement totals are mutable. It retains the existing two-request concurrency limit and bounded per-batch deadline. Provider failures and deadline exhaustion preserve prior values; this is not a claim that every field can always be obtained in one pass.

## Verification

55 Steam parser, discovery, status, enrichment and owner tests pass. New regressions cover mutable details on records with known free/release state, explicit zero and empty collections, missing/malformed optional values, and changed/missing/malformed preferred artwork. Existing single-response test verifies no duplicate appdetails request.
