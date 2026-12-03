# Site lifecycle audit — 2026-12-03

Live source was inspected over read-only SSH before changes. Live `app.js` SHA256 was `43603222f9c44ecacf9d619197eafbad9f0466de4487c12b13293e54d6650f25`; live `index.php` was `df7edfa4bd4ae75ac4a61c409a3f9df4e419715613a94e2530d444a949ee399a`.

## Findings and fixes

1. Visible mobile cards with an unknown rating/release date immediately issued another card-metrics read, despite the list already containing canonical database values. The response could then schedule provider refreshes simply by browsing. `applyCatalog` now seeds the bounded metrics cache from each returned page and the observer skips recently checked values. Viewing cards no longer schedules provider refreshes. Explicit game detail refresh remains. The backend counterpart is owned by the consistency agent.
2. Every cold game-detail load awaited a separate generation request after five seconds, then requested details. A detail read already returns the current generation. Cold misses now issue only the detail request; cache hits still verify the generation before returning saved details.
3. API fetches/body reads had no general deadline, leaving loading states or two-slot enrichment lanes stuck indefinitely on a stalled response. The helper now bounds both response headers and JSON parsing to20seconds (read) or65seconds (explicit refresh), forwards caller cancellation, and cleans up timers/listeners. Timeouts display a retry message; cancellation stays an AbortError.

No initial HTML streaming change was made. The parent's indexed title pagination fix was already live; this audit does not claim a new TTFB improvement. No database, live files, collector, cache schema or index was mutated. Existing ordinary-v2-generation behavior and staged Steam review-chart mounting are preserved.

## Validation

- `node --check host/site/app.js`
- `node test_site_lifecycle.cjs`: body-stall deadline, caller abort, cold detail single request, warm detail generation validation, newer generation invalidation, canonical page metrics reuse.
- `node test_chart_reviews.cjs`: existing Steam/mobile history compatibility remained passing.

For deployment, use the final combined app.js after other agents finish, update its index.html asset-version hash, and validate in an authenticated browser. A real browser performance trace was not captured in this audit.
