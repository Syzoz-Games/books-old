# Static asset and loading audit

Read-only live audit on 2026-12-03. No server configuration, authentication, session, markup, CSS, JavaScript, or deployment changed by this audit.

## Evidence

The live document references **60 unique local CSS/JS assets**, totaling **488,180 uncompressed bytes** at inspection. No duplicate asset URLs were found. All scripts use `defer` except the **310-byte** theme bootstrap; that script sets the initial dark theme and saved density before painting, so deferring it would risk a visible theme/density jump.

There are no CSS `@import` declarations, `@font-face` rules, or external font downloads in the inspected stylesheet set. No extra font preload is warranted.

Live HTTP responses confirm:

- `app.js` is Brotli compressed from **65,465 to 19,130 bytes** when the client accepts Brotli.
- The inspected install-chart stylesheet is **2,182 bytes compressed**.
- Versioned CSS and JavaScript have `Cache-Control: public, max-age=31536000, immutable`.
- Compressed responses carry `Vary: Accept-Encoding`.
- An unauthenticated catalog API request returns **401** and **no-store/no-cache**; no API cache-policy change is proposed.

These observations establish that compression and repeat-load static caching already work. They are not a browser waterfall, main-thread trace, FPS measurement, or proof that asset loading is the largest remaining bottleneck. Do not claim a loading speedup from this audit.

## Concrete correction for root deployment

Two references still use fixed `v=1` URLs under a one-year immutable cache policy:

| Asset | Current reference | Verified content-hash reference |
|---|---|---|
| `check-editor.css` | `check-editor.css?v=1` | `check-editor.css?v=ca9c74e05c99` |
| `check-editor.js` | `check-editor.js?v=1` | `check-editor.js?v=1e2f061554fc` |

Their inspected sizes are 2,868 and 3,380 bytes. The values above are the first 12 SHA-256 hex characters, matching the site's existing asset-version convention. Root should re-hash the owning files immediately before replacing these two references in the live document, because the files can change after this audit. This prevents a later edit from remaining invisible behind the fixed immutable URL; it does not itself change appearance or reduce payload size.

No new runtime asset-hashing code or alternate deployment mechanism is added. Hashing belongs in the existing deployment process, rather than adding 60 file reads to every authenticated page request.

## Deliberately unchanged

- No bundling or lazy removal of feature modules without a browser trace and dependency proof. Their current deferred order remains intact.
- No removal of Trends modules merely because the current panel is disabled; dependencies require separate proof.
- No public caching of authenticated HTML or API data.
- No changes to glass, glow, animations, fonts, layout, popup behavior, or visual hierarchy.
