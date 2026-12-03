# Keyboard and focus audit — 2026-12-03

Scope: read-only inspection of the current catalog scripts and available CSS. No production changes, deployment, SSH mutations, visual redesign or shared-source edits by this audit. Source lines below are the inspected snapshot; concurrent polish work can move them. Findings are source-confirmed interaction paths, not a claim of a full screen-reader/browser audit.

## Authorized follow-up

The root subsequently assigned `country-ratings.js` to this agent. Its keyboard opening now focuses Close on the first activation, loaded content preserves focus only when it was inside the panel, hover does not steal focus, and pointer-leave dismissal preserves an actively focused dialog. Escape restores focus without scrolling. Canonical rating updates share the initial action wording. No styling or layout changed, and no commit or deployment was performed by this agent. `test_country_rating_focus.cjs`, existing freshness tests, syntax and diff checks pass. The Copy ID and chart findings remain with their respective owners.

## Concrete findings

### Country ratings: first keyboard activation does not enter the dialog; loading can discard focus

`host/site/country-ratings.js:33–37` creates a nonmodal `role="dialog"` popover. The first keyboard click takes `else open(b)`; `open` does not focus any element. Only a second activation while already open (`e.detail===0`) focuses `.ratings-close`. Furthermore `paint()` replaces the entire panel with `innerHTML`, removing that focused close button if a delayed response arrives.

Reproduction: Tab to a mobile rating button, press Enter once, and inspect focus: it remains on the trigger. Under delayed rating loading, activate a second time to focus Close, then let the request resolve: the focused node is removed.

Minimal correction: pass keyboard intent into `open`, focus Close for keyboard activation only (never steal focus on hover), and preserve/refocus the equivalent Close control when `paint` replaces a focused descendant. Keep Escape's existing close-and-restore behavior. This requires no CSS, size, color or animation change. Also avoid pointer-leave dismissal while keyboard focus is inside the panel.

### Copy ID: the accessible name remains “Package name copied” after the button resets

`host/site/app.js:519` sets `aria-label="Package name copied"` on successful copying. Its 1,800ms callback restores only text and CSS class; its failure branch also leaves the label unchanged.

Reproduction: open game details, copy its ID, wait for visible “Copy ID” to return, and inspect the button's accessible name. It still announces the completed state on subsequent focus.

Minimal correction: restore the original accessible name (or remove the temporary `aria-label`, allowing the restored text to label it) in the timeout and failure paths. Preserve the existing success styling and timing. Reported to the root/app owner; not edited here.

### Review chart toggle announces installs

`host/site/install-chart.js:87` renders the `reviews` heading correctly, but the Total switch's accessible name/title say “lifetime install totals” for every non-player metric.

Reproduction: render `installHistoryChart('reviews')` and inspect the Total switch label/title. It describes installs despite being a reviews chart.

Minimal correction: derive those strings from the metric; visible layout can remain identical. Reported directly to the chart owner.

### Rating refresh drops the trigger's action wording

`host/site/country-ratings.js:27` initially labels mobile rating buttons with “Rating by country”. Canonical refresh in `remember`, line 18, replaces the label with only the score. `aria-haspopup` remains, but the descriptive action text is lost.

Minimal correction: share the score/action label builder between initial markup and refresh, preserving the action suffix for elements with `data-ratings-package`. Steam's static image-style score should retain its score-only label.

## Confirmed existing support

- Catalog grid cards handle Enter and Space explicitly; table titles/icons are native buttons (`app.js:127,131,554`).
- Screenshot viewer uses native modal dialog behavior, named close/previous/next buttons, a status caption and arrow navigation. A separate owner is testing its lifecycle fixes.
- Notification controls have names, pressed states and dialog semantics; close restores focus to the bell trigger. Its lifecycle owner is testing asynchronous navigation behavior.
- Chart SVG is keyboard-focusable and supports Arrow keys, Home, End and Escape; focus-visible styles are present. Chart interaction ownership remains with the chart agent.
- Ad-network links, developer links, preview arrows and back-to-top have explicit focus-visible treatments in the available CSS.
- Popup glass reflection/aura animations are paused in the current stylesheet. Reduced-motion overrides exist for preview transitions, developer loading and the glass layers; back-to-top consults the user's reduced-motion preference.

## Verification limits

`host/site/index.php` loads a deployed `index.html`, but that template and several base/menu assets are absent from this checkout. Therefore the account menu, custom select keyboard behavior, full-page focus order, contrast ratios and every native dialog's rendered accessible name cannot be conclusively audited from these files. Do not report those as passed. No live tab was opened or changed by this audit, and no FPS or screen-reader performance claim is made.
