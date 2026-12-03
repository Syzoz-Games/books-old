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

## Deployed rendering check — 2026-12-03

- Reloaded the dedicated task tab and confirmed all nine supplied deployment asset versions, including app `c481a7fe5dad` and install-chart `817723186798`.
- Arrow Maze Crush visibly retains the purple/teal/red material, colored icon and controls. Chart is wider with latest/day, peak/day, observation count and CSV control. Revenue now shows a larger horizontal Coming soon badge.
- Computed `filter` and `backdrop-filter` are `none` on all three sampled panels. No `.glass-aura` nodes remained in the sampled popup. This removes the baseline nested blur work; no numerical frame-rate claim is made.
- Chart keyboard ArrowRight advanced observation index from 4 to 5. CSV control was activated, but browser download waiting timed out; downloaded-file correctness is not established by this run.
- Developer view correctly showed GOSA STUDIO and its four games. Subsequent Back/screenshot interaction unexpectedly reached Flappy MO. Concurrent-tab interference versus an application navigation defect is unresolved; parent notified before attributing it to product code.
- Screenshot viewer did open with two Flappy MO images and a 1–2 / 3 status. Arrow/close checks were interrupted by changed state and are not recorded as passing.
- Mobile viewport and postdeploy page/reopen/scroll regression checks remain pending.

## Final restored-glass deployment — supersedes flattened rendering above

- Verified live asset versions: app `40cefc4ad1ed`, chart JS `3973bb920c77`, chart CSS `440fd05c5f5f`, ad-networks CSS `84180387c3b4`, ad-networks JS `21d6a80e322e`, backdrop JS `4c567a255e66`, navigation `18364eba2ffb`, notifications `c7066cd3d78e`.
- Original colored glass/glow is restored. All three panels again compute backdrop blur18px and aura blur8px. All six glass-motion/glass-aura-mask pseudo-element animations compute `animation-play-state: paused` on desktop and mobile. Prior none-filter findings are obsolete.
- Desktop screenshot shows compact chart summaries and preserved colors. Plot measured 674px wide by104px high. Header no longer has the earlier tall summary row; exact combined header height was not measured.
- Removed disclaimer/check-time messages are absent. Ad-networks footer still contains only the useful View app-ads.txt link, as designed; whole footer is not hidden.
- Responsive390×844 screenshot retains chart, controls, colored glass and action dock. Document scrollWidth/clientWidth both390; active popup scrollWidth/clientWidth both352: no horizontal overflow.
- Captured warning/error console list empty. Temporary viewport reset successfully before interruption. User tab untouched.
- Resumed tab became detached after interruption, so no further browser checks were claimed.
- Earlier unexpected developer opening is explained by clicking the large article center, which can land on its child developer button; exact game-title click opened Arrow Maze Crush correctly. No evidence from that sequence proves a navigation defect.
