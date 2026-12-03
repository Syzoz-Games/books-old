# Portal pipeline panel styling

Implemented `host/portal/assets/pipeline-panel.css` for the new `/me` sync panel. All selectors use the pipeline component namespace; the standalone page uses `body.pipeline-page`. Existing account screens and legacy shared stylesheet files are untouched. No deployment or pipeline control action was performed by this agent.

The component retains the portal's purple/neutral palette, with explicit light and dark tokens. Three ordered stages are displayed horizontally at wide widths and stacked below 900px. Statuses have visible text; color is supplementary. Counts use tabular numerals. Controls have a minimum 40px height and visible keyboard focus. Native progress elements preserve accessible semantics supplied by the markup. Reduced-motion and forced-colors styles are included; progress does not require animation or backdrop filters.

## Verification

Rendered the actual `host/portal/app/sync-view.html` markup using an isolated headless Chrome profile and CDP device emulation. The fixture populates illustrative progress and metrics without fetching a real endpoint or clicking controls.

- 1440px dark: no horizontal overflow; three stage columns.
- 390px light: no horizontal overflow; one stage column; controls wrap cleanly.
- 320px dark: no horizontal overflow.
- 768px light: no horizontal overflow; one stage column after tablet layout adjustment.
- All 15 sampled text/background token pairs exceed WCAG 4.5:1 normal-text contrast. Lowest sampled ratio: 5.97:1 (light active status). Light muted text: 6.13:1; dark muted text: 8.00:1.
- Fixed the standalone page's default serif font/margin by coordinating `body.pipeline-page` with the UI agent.
- Fixed notice/summary spacing that was overridden by a more specific paragraph reset.

Local screenshots: `/tmp/catalog-portal-preview/actual-dark-1440.png`, `/tmp/catalog-portal-preview/actual-light-390.png`, `/tmp/catalog-portal-preview/actual-dark-320.png`, `/tmp/catalog-portal-preview/actual-light-768.png`.

This is synthetic layout/accessibility verification, not a live authenticated portal test. Actual status payload rendering, parent iframe sizing/theme propagation, and endpoint authorization need the integration verification before release.

## Live iframe verification after canvas fix

Verified the actual authenticated `https://syzoz.com/me/#sync` Chrome tab after the parent deployed CSS `c479e47b7e43` and the frame-height observer. No pause/resume controls were clicked.

- At a tall 1440×1400 viewport, dark and light themes both showed the panel followed by the normal workspace background, with no white rectangle beneath the footer.
- Parent iframe measured 664px high against panel 661.03px (frame border/rounding allowance only). Root iframe canvas computed to `rgb(16, 19, 24)` in dark theme and `rgb(246, 247, 251)` in light theme.
- Mobile 390×1200, both themes: full-page inspection showed no horizontal clipping or extra footer canvas. Frame 1468px versus panel 1465.19px. When a live retry warning appeared, the frame resized to 1557px versus panel 1554.06px, proving height adjustment on changing live content.
- Restored the user's dark theme and reset temporary viewport overrides to the original desktop size.

This closes the prior iframe/background visual-verification limitation. Pipeline collection completion is outside this visual check.
