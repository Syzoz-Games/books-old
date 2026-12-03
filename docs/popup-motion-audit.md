# Popup motion lifecycle

Inspected the deployed catalog scripts and styles on 2026-12-03. Implemented locally; no deployment by this agent.

## Confirmed unnecessary work

`card-preview.js` stopped its carousel on document clicks, scroll, and hidden-page events, but not on keyboard/programmatic opening of the game dialog. Its three-second timer could therefore keep swapping screenshots behind the modal/backdrop. Reduced-motion mode removed transitions but still advanced screenshots automatically. Transition RAF callbacks and old-image cleanup timeouts were not cancelled when the preview closed.

The revised module:

- Stops and clears carousel/transition work on dialog opening, hidden document, and page exit.
- Blocks new hover preview work while the game dialog is open.
- Rejects delayed detail/image results after the preview becomes inactive.
- Keeps manual screenshot arrows working in reduced-motion mode, without automatic cycling.

`test_preview_motion.cjs` exercises visible cycling, keyboard/programmatic modal opening, queued transition cleanup, reduced-motion manual controls, late asynchronous responses, hidden-page events, and page exit. It passes, as does `node --check host/site/card-preview.js`.

## Coordinated findings

- The filter bar has an infinite background-position gradient animation underneath the blurred modal. `popup_paint` owns pausing this background activity.
- `popup-backdrop.js` observes all subtree child mutations, including unrelated chart/tooltip content, and can schedule geometry reads. `popup_media` owns filtering/coalescing that observer and close/visibility lifecycle.
- Glass reflection animations were already declared paused in the inspected live CSS; do not claim they were continuously animating.

No frame-rate improvement is claimed from the lifecycle fixture alone. A live rendering/performance check remains necessary after the combined popup changes are deployed.
