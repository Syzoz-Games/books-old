# Chart and detail audit

2026-12-03, staged changes only. Preserve the pending Steam review-history implementation and existing concurrent-player support.

Verified defects and fixes:

- Default chart range used the count of saved days, not their age. Two observations20/40daysold opened an empty48hour chart. The default now includes the latest two valid observations using existing range options; future/invalid observations do not determine the range.
- Known-to-unknown or unknown-to-known observation sources were treated as compatible and could fabricate growth. Any source transition now starts a new baseline. Total-mode paths also break at source transitions.
- Multiple baseline segments overwrote one another in SVG generation. All segments are retained.
- Pointermove scanned every observation and rebuilt/formatted/repositioned the same tooltip on every event. Nearest selection now uses binary search; unchanged selection does no additional tooltip work. Date formatter is reused across selections.
- Empty-range ownership history labeled the saved number as installs. It now says estimated owners; baseline text also uses the correct metric.
- Detail estimate flag used truthiness, so string`0` could label counts as estimated owners. It now uses the normalized view model flag. Explicit zero review counts render as`0 reviews`.
- Steam detail text and release date now prefer canonical game fields. Site consistency audit verified current database reader does not require old nested Steam description aliases.

Validation: `node --check host/site/install-chart.js`, `node --check host/site/game-details.js`, `node test_chart_reviews.cjs` pass. Regression checks cover source boundaries, sparse default range, future samples, zero counts, actual elapsed intervals, downward corrections, baseline geometry, canonical description/date, and4096sample nearest lookup using fewer than20indexedreads.

No production deployment or database writes. No full browser render/performance trace performed in this audit; synthetic algorithm checks do not establish end-to-end frame rates. Screenshotfallback remains unchanged because the current reader does not distinguish absent Play media from explicitly empty media.
