# Site motion and polling lifecycle

Read-only live source inspection and local implementation, 2026-12-03. No deployment or browser changes.

## Preserved appearance

No CSS, glow, glass, border, blur, color, size, or visible animation definition was changed. The background texture is already static. Existing popup glass and screenshot preview visibility handling was left alone. Trends is disabled and was not modified.

## Concrete changes

- `navigation.js`: the filter gradient previously continued advancing when its entire bar was outside the viewport. One `IntersectionObserver` now pauses only that offscreen animation. Hidden/page-hidden states also pause it. Returning to the visible page restores the original inline state, allowing the original stylesheet—including existing modal/reduced-motion rules—to control the animation. Pausing does not reset its position. The observer disconnects on pagehide and reconnects once on BFCache return. No scroll polling or animation frame loop was added.
- `store-notifications.js`: the previous 60-second poll timer repeatedly woke even when the document was hidden, although the fetch itself was skipped. Hidden tabs now have no pending polling timeout. Showing the page performs the existing refresh and schedules one timer. Pagehide stops the timer; BFCache return resumes once. A read already in flight is allowed to finish and cannot restart polling while hidden. POST actions and notification rendering are unchanged.

Both files were copied from the current live source before these isolated changes because their baselines were not previously tracked in this checkout.

## Validation

- `node --check` on both changed scripts passes.
- `test_site_filter_motion.cjs` passes: unchanged visible inline state, offscreen pause/resume, hidden state, preservation of a prior inline override, pagehide teardown, one BFCache observer, and unsupported-observer fallback.
- `test_site_notification_lifecycle.cjs` passes: hidden startup makes no request/timer, visible 60-second polling remains, hide clears the timer, visible return refreshes, pagehide suppresses work, BFCache returns once, and an in-flight read finishing after hide does not revive polling.

These are lifecycle proofs, not measured FPS or page-load improvements. The optimization avoids invisible work and does not claim to resolve all site performance costs.
