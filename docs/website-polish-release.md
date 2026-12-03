# Website polish release — 2026-12-03

Ten agents audited separate interaction, rendering, accessibility, asset and layout areas. Root reviewed the combined patches and deployed the release with backups at `/home/syzondmr/catalog-pipeline-release/website-polish-20261203-152218`.

## Changes

- Popup scrollbar responds to asynchronous content expansion without repeated geometry reads. Cached charts suspend/resume on close, visibility and pane transitions; permanent cleanup occurs only on removal.
- Chart pointer handling coalesces to one animation frame; keyboard selection, ranges, totals and cached navigation retain state. Review controls announce reviews correctly.
- Screenshot viewers avoid accumulating parent listeners, sharing one displayed DOM image between viewers, stale navigation and detached opening.
- Card previews remain within narrow viewports and retain at most two prefetch image references.
- Notifications reject stale navigation after close/reopen and preserve destination focus. Country ratings move/preserve keyboard focus correctly. Copy feedback resets accessible labels.
- Filter changes cancel pending search debounce; hidden-page animation handling works without IntersectionObserver. Lazy images do not begin loading from hidden-tab callbacks.
- Ad-network settled-response cache is bounded to 32 entries, with separate temporary in-flight deduplication. Removed footer messages remain removed.
- Admin sync panel survives browser back/forward, preserves focused run links during polling and avoids redundant height writes and unchanged announcements.
- Mobile popup actions and full-width release statistics fit 320px and 390px. Desktop header remains 203.8px; original glass, glow and colors remain, with six rotating layers paused.

## Verification

All 20 JavaScript suites pass, including new mounted chart lifecycle, screenshot races, cache bounds, notification navigation and keyboard-focus tests. PHP template lint passed locally and on the host. All 13 deployed assets/templates matched their release checksums; entrypoint content-hash versions were updated. Final narrow popup CSS hash is `c1ed07cb19c6`.

Live own-tab browser checks verified desktop/mobile layout, retained glass/static effects, chart close/reopen and range/Total switching, screenshot navigation/closing, and no captured console errors. No measured FPS or whole-site performance guarantee is claimed.

Catalog collection continued independently throughout this release. Run 47190228917 had eight active jobs and zero failures at the latest check. Complete Play → Steam → indexing → next-cycle proof is still outstanding.
