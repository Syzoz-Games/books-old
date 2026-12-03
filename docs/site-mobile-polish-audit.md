# Chart mobile polish audit — 2026-12-03

CSS-only, local candidates. No production deployment, catalog mutations, or admin-control actions.

## Verified defects and fixes

- At 390px the live header had no visible brand. The current DOM contains only `.brand-name`, while legacy account.css hides that class below 440px (the previous separate icon no longer exists). `navigation.css` now keeps the wordmark visible and scales it from 16–20px below 440px. The existing desktop size and header actions remain unchanged.
- At 390px the catalog result summary was squeezed to 58.2px wide alongside wrapping controls, splitting the count across two lines and vertically centering it beside three rows of controls. `niche-view.css` now stacks the summary above the controls below 650px. All controls keep existing shared styles and flex wrapping; no JS, filtering, grouping or layout order semantics changed.

## Verification

Read-only Chrome inspection reproduced both defects on the authenticated live catalog. A local fixture then used the actual live stylesheets in original order and the observed header/results markup, with only candidate CSS overrides.

- 390px before: brand `display:none`; result summary 58.2px wide / 37.2px high; toolbar 112.6px high.
- 390px after: brand visible; summary 362px wide / 18.6px high; toolbar 76px high with both grouping toggles shown.
- 320px: document width and scrollWidth both 320; wordmark right119.5px and action group left173px, so no overlap. Light-mode visual check passed.
- 1440px: results layout remains flex row, wordmark remains 30px; no horizontal overflow.
- Browser viewport reset and temporary tabs closed. Fixture uses placeholder action glyphs, so this check proves geometry rather than icon rendering. Existing production icons were unchanged.

## Deployment

Only replace `navigation.css` and `niche-view.css` in public_html/chart and update their existing index.html asset versions to candidate hashes. Original live versions: navigation `4e3ded7955e3`, niche-view `629ac94f8e91`. No new stylesheet reference is needed. Root owns deployment and final live verification.
