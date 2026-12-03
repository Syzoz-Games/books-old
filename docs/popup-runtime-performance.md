# Popup runtime and navigation optimization

Local implementation, 2026-12-03. No deployment by this agent.

- The external popup scrollbar previously measured the dialog and dock and wrote track geometry on every captured scroll event. Scroll bursts now coalesce to one animation frame; ordinary scrolling only reads the current pane range/position, while resize/open/view changes recalculate track geometry. Closed dialogs do no geometry work. Thumb dragging remains immediate.
- Catalog paging now retains the existing DOM until the replacement request succeeds, instead of rendering an empty results set and clearing it again before fetching. Existing loading/ARIA state and stale request isolation remain intact.
- Long provider refreshes receive a view-scoped abort signal. Closing or switching the popup cancels obsolete client refresh connections and prevents queued/retry work from starting; shared saved-detail reads remain coalesced and can populate the cache. This does not claim that aborting a browser connection cancels already-running server-side PHP/provider work.
- Per-view refresh keys prevent a new view from inheriting an aborted predecessor's refresh promise, while the existing per-package enrichment group still serializes same-game work.

## Verification

`test_popup_runtime.cjs` verifies a 50-event scroll burst schedules one frame, skips repeated dialog measurements, updates once on resize, skips closed geometry, preserves thumb dragging, retains existing page content, and aborts obsolete refreshes without error banners/retries or cancelling shared saved reads. Existing site lifecycle, navigation race, and request race suites pass. JavaScript syntax passes. No live frame-rate or network timing improvement has been claimed.

Files: `host/site/app.js`, `test_popup_runtime.cjs`, `test_site_navigation_races.cjs`.
