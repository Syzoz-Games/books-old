# Live visual audit — 2026-12-03

Read-only inspection of `https://syzoz.com/chart/` in a dedicated task Chrome tab (1631232854). No user tab was touched; viewport override was reset before finishing. Other polish-agent changes were still local, so these observations describe the then-live assets.

## Confirmed defects

1. **Mobile identity actions clip at the popup's left edge.** At 390×844, Arrow Maze Crush's Copy ID button measured x=14.36–71.44px while the popup starts at x=18px and content starts at x=39px. The screenshot visibly clips the button's left edge. The icon is 104px wide; its centered two-action row is wider and spills left. Owning markup: `host/site/app.js` `detailIdentity()` (`.game-identity > .identity-actions`, around line 407). Fix the narrow-screen action-row alignment/wrapping without changing the desktop 152px identity layout or reducing button text.

2. **Mobile release stats occupy a narrow first column rather than the available panel width.** In the same popup, `.game-stats` is 312px wide but 338.06px high. The third release block sits below installs in the narrow left column; `Jul 24, 2026` wraps across lines and the accompanying first-seen/info text adds height. Rating retains the wider right column. A narrow-breakpoint full-width release row would use the available panel width and avoid the tall empty rating-side area. Owning markup: `host/site/game-details.js` `detailStats()`; related shared selectors in `host/site/ad-networks.css` around lines 10–13 and 56. Verify against the base stylesheet's grid declaration before patching; this audit did not edit it.

## Passed observations

- Desktop viewport 1912px: document width also 1912px; popup 1180px wide with no inner horizontal overflow (client/scroll widths both1178).
- Desktop game heading height203.80px: compact layout retained. Wide chart, controls and CSV visible without overlap with close button.
- Original icon-colored glass/glow visibly intact. All six `.glass-motion` / `.glass-aura-mask` `::before` animation play states read `paused`.
- Revenue preview retains its DEMO/sample-data wording and legible Coming soon badge. Desktop revenue/ad-network sizing did not show clipping or unintended whitespace.
- Ad-network footer shows only the app-ads.txt link, without the removed explanatory/timestamp text.
- Mobile390px document width390px; no page-level horizontal overflow. Popup close button is within viewport (x321–361); all five bottom action tiles fit (x18–371.80).
- Mobile screenshot viewer opens above the popup, shows its close/navigation controls and two portrait images within viewport; nested close returns to game popup and then catalog correctly.
- Mobile catalog controls wrap within viewport; sort dropdown stays within left/right bounds and extends through its scrollable options area. No observed toolbar overlap regression.
- No captured browser console warnings/errors during the inspected interactions.

## Limits

No FPS/frame-timing claim. Hover-preview visual verification was not performed (no supported hover method in this browser surface); another agent owns its positioning regression tests. Mobile lower revenue/ad-network sections were structurally present but not separately screenshot-inspected. This is not a whole-site accessibility certification or a post-deployment check of the new agent patches.

## Mobile implementation follow-up

Added a mobile-only override in `host/site/ad-networks.css`:

- Release cell uses `:last-of-type` so appended decorative `<i>` glass layers no longer break its full-width mobile row.
- Header identity actions receive their own shared grid row instead of overflowing the 104px icon column. They remain outside the developer text column.
- Desktop rules, material/glow layers and chart rendering are unchanged.

Verified with a local HTML fixture using the fetched live base/theme CSS plus the current repository styles. This is layout verification, not a deployed-site claim. Browser viewport was restored afterward.

| Width | Header before → after | Stats before → after |
|---|---|---|
| 320px | 416 → 438px | 297.03 → 266.75px |
| 390px (initial fixture) | 398 → 396.47px | 297.03 → 248.16px |
| 1440px | 239 → 239px | 108 → 108px |

At 320px the safe action row makes the header 22px taller, but the corrected stats reclaim 30px, reducing combined content height. At 390px both sections shrink. The 390px initial fixture had an encoding issue in its arrow glyph, so widths differ slightly from actual production text; the overlap/clipping correction does not depend on that glyph. The desktop and 320px final measurements used UTF-8.
