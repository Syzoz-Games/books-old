# Catalog rendering work audit

2026-12-03. Local implementation only; no deployment or browser manipulation.

## Changes

- Reuse the same default-locale number, compact-count and short-date formatters across card rendering. Formatting options and displayed strings are unchanged. A browser language change or return to the window invalidates the formatter set so new locale/time-zone settings are picked up.
- Clicking the already selected Grid/Table control is now a no-op. Previously it rebuilt every visible card/table row, re-registered image/metrics observers and discarded DOM state even though the requested view was unchanged. A real view change still updates selection, persistence and renders once.
- No CSS, effects, spacing, colors, dimensions, or popup lifecycle changes.

## Evidence and limits

A bounded local Node benchmark with 100 rows, each formatting one compact count and two dates, averaged 11.49 ms per pass with repeated formatter construction versus 0.25 ms with reuse over 30 warmed passes. The strings were identical. This isolates formatting work; it is **not** a browser frame-rate measurement or a whole-page speedup claim.

`test_catalog_render_work.cjs` checks exact output parity for en-US/de-DE/ar-EG, null/invalid values, date boundaries, bounded formatter construction, locale/focus reset and no redundant render/storage writes on repeated view selection. Existing navigation, request-race, popup-runtime and lifecycle regressions pass. JavaScript syntax and diff whitespace checks pass.

Files: `host/site/app.js`, `test_catalog_render_work.cjs`.
