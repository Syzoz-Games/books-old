# Asset loading polish audit — 2026-12-03

Read-only runtime-source audit of the current checkout. Only this report was written; no production assets, database, SSH state, deployment, or commit changed. Existing glass, glow, colors and layout should remain intact.

## Concrete findings

### 1. Bound the ad-network response cache

`host/site/ad-networks.js:13–20` stores a promise for every distinct package in `adNetworkRequests`. Expiration only prevents reuse; expired entries are never evicted unless the same package is requested again or fails. A long catalog-browsing session therefore retains all successful response objects and settled promises.

A Node VM probe of the actual current `loadAdNetworks` implementation loaded 100 distinct packages, advanced the test clock beyond all expirations, then loaded a new package. The Map still contained **101 entries**. No network was used in this probe.

Recommended fix: a small bounded settled-response LRU, with expired-entry eviction during insertion. Preserve in-flight deduplication and do not abort a request merely because another retained pane shares it. Verify failure cleanup only deletes the matching entry, so an old rejected request cannot erase a newer retry for the same package. Add deterministic tests for capacity, expiration, concurrent reuse and stale rejection.

### 2. Do not expose lazy image URLs after the tab becomes hidden

`host/site/visible-images.js:7–23` checks pane/modal/CSS visibility but does not check `document.hidden` before setting `src` and `srcset`. Its visibility listener cancels a refresh RAF, but cannot cancel an already queued IntersectionObserver callback. Such a callback can start a new image request after a tab is hidden.

A Node VM probe ran the actual observer callback with `document.hidden=true` and a valid positive intersection. The image acquired its fetchable `src`, confirming the missing guard. Existing `test_popup_media.cjs` checks hidden RAF cancellation, not this observer-delivery case.

Recommended fix: reject hidden-document entries before exposing URLs, leaving them pending for the existing visibility-resume refresh. Test hidden observer delivery followed by visible resume; retain the current responsive sizes → srcset → src ordering and visible-only loading policy.

### 3. Defer offscreen ad-network discovery as an optional improvement

`host/site/app.js:506` calls `mountAdNetworks` immediately after rendering the popup. `ad-networks.js:54` immediately starts the endpoint request, even if the Ad Networks section is below the popup viewport and the user never scrolls to it. The request has a 40-second abort bound but no pane visibility subscription.

This is source-proven eager behavior, not proof that the endpoint is the largest latency cost. A viewport-gated mount could avoid unnecessary provider requests during rapid popup switching. Preserve the existing placeholder and render data immediately from a valid cache when available. Only cancel genuinely unshared pending work; retained/reopened panes must resume correctly. Measure requests avoided before claiming a speedup.

## Existing protections retained

- Card icons and screenshot-strip images use inert `data-lazy-src`; responsive URLs are assigned only at intersection.
- `visible-images.js` releases detached pending images individually and no longer reobserves the whole catalog for unrelated text removals.
- Screenshot viewer uses a bounded URL-keyed image pool; another assigned agent owns its lifecycle improvements.
- Preview, notification and navigation visibility lifecycle work is owned by other agents; no overlapping changes were made here.
- Static compression/deferred loading were previously measured in `docs/site-asset-performance-audit.md`. Its old fixed `check-editor?v=1` finding has already been corrected by root; it is not a new outstanding recommendation.

## Verification limits

The checked-in `host/site/index.php` reads a host-owned `index.html` which is not present in this checkout. Therefore this audit cannot independently recount the currently deployed asset references, prove fresh content hashes in that HTML, or rule out live duplicate tags. Root should verify updated asset hashes against the deployed document during release. The earlier 60-asset count/compression measurements are historical evidence, not a new live measurement.

No browser waterfall, FPS trace, live heap measurement, authenticated-page timing or actual HTTP request count was captured. The two VM probes establish the specific cache/hidden-callback behaviors only. No bundling, removed modules, reduced image quality, visual simplification or cache-policy changes are proposed.

## Implemented follow-up (local, not deployed by this agent)

Root authorized fixes for findings 1 and 2. `ad-networks.js` now keeps at most 32 settled responses in an access-ordered LRU, removes expired responses on access, and keeps active requests in a separate map until settlement or their existing 40-second abort timeout. This preserves shared in-flight requests during cache churn. The active map is transient and follows actual concurrent requests; the 32-entry bound applies to retained settled cache entries, not a new concurrency throttle. Errors clean up only their matching active entry. The footer and eager/offscreen mount behavior are untouched.

`visible-images.js` now checks `document.hidden` before exposing lazy URLs. Hidden observer deliveries leave images pending; the existing visibility listener reobserves them on return.

`test_asset_loading.cjs` passes cache capacity, LRU promotion, expired distinct entries, in-flight deduplication during churn, timeout cleanup/retry, short pending-result TTL, hidden observer callback, visible resume and responsive attribute-order cases. Existing `test_popup_media.cjs` and JS syntax checks also pass. No CSS or appearance changes.
