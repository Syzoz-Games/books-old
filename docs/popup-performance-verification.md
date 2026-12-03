# Popup performance verification

## Live baseline — 2026-12-03

Dedicated authenticated Chrome task tab; the user's active catalog tab and search were not changed. No catalog edits or pipeline controls used.

- Opened Wood & Bolts +, switched to developer Edguerrero, returned with Back, closed, and reopened. Correct title/view throughout; cached reopen showed loaded content without a placeholder at the first DOM observation.
- Popup stayed open through native wheel actions. The native input/readback timing is not a reliable frame-time measurement; no FPS or scroll smoothness number is claimed.
- Page 1 → 2 → 1 completed with 100 cards and matching first-item/page labels. The result area temporarily had zero cards during loading, then filled; no repeating reload loop observed in this bounded sequence.
- Console warnings/errors: none captured during the sequence.
- DOM baseline: 412 descendants in the sampled game dialog. Three large scrolling panels (`game-stats`, `revenue-demo-chart`, `ad-networks-panel`) each had `backdrop-filter: blur(18px) saturate(1.6) brightness(1.12)`. Three `glass-aura` nodes used `filter: blur(8px)`.
- Current live app source captured at `/tmp/popup-perf-baseline-app.js`; its scroll handler calls layout-reading and style-writing `updatePopupScrollbar` directly for every captured scroll event. This is source evidence of avoidable work, not a measured performance attribution.

Browser API exposes DOM inspection and console logs, but its read-only page scope does not expose the Performance API. Therefore network timing/request counts and browser frame-rate claims are not available through this run. Post-deployment behavioral/visual checks remain pending.
