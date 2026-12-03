# Frontend requests and live-update audit — 2026-12-03

Scope: `host/site/app.js`; no production deployment or database mutations by this audit.

## Corrected defects

- A request captures the current catalog revision before fetching, but `api()` observes the response's newer revision before the caller caches it. The page and detail caches previously stored that fresh response under the obsolete pre-request key. A repeated read therefore missed the cache during collection. Cache insertion now uses the response's revision and only retains it when it still matches the observed current revision. The cache-hit path recalculates its key after generation verification. A late old response is never cached as a newer snapshot.
- `withKnownCardMetrics()` treated an explicit canonical null as a missing field. A newly verified zero-review detail (`rating: null`, `rating_count: 0`) could therefore regain the stale card's non-null score. Fallback now fills only absent canonical properties; an explicit null remains authoritative. The visible-card merge also applies the zero-review score clear while retaining its existing missing/other-null preservation rules.

## Verified behavior retained

Ordinary increasing `v2:` revisions clear stale caches but do not clear visible games, close the detail popup, cancel pending requests, or restart initialization. Older revisions do not move the browser backwards. There is no periodic generation polling timer in this file; generation verification happens on cache use or returning to a visible tab. Page request cancellation, bounded connection/body reads, and detail request deduplication remain intact.

## Validation

- `node --check host/site/app.js`
- `node test_site_request_races.cjs`: increasing/late generation behavior; current response cached under its own revision; an immediate repeated page read performs one API read rather than two; late stale responses are not cached as current; explicit zero-review score clear; absent-field fallback; detail cache revision.
- `node test_site_lifecycle.cjs`: bounded body/network reads, cancellation, detail generation reuse, canonical metrics reuse and row synchronization.
- `node test_chart_reviews.cjs`: existing chart compatibility.

All passed. These are deterministic frontend regression checks, not proof of end-to-end latency under real simultaneous browsers. Independent verification was requested from `site_verify` before rollout.
