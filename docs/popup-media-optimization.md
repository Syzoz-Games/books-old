# Popup media and observer optimization

Implemented locally; no deployment or live frame-rate claim by this audit.

## Findings and changes

- `screenshot-viewer.js` previously retained every decoded screenshot in a per-viewer Map. The popup history can retain 12 panes, multiplying retained decoded images. A page-wide six-entry LRU now shares decoded images by exact source URL. Changed URLs cannot reuse old content. Decoding is asynchronous; failed loads are removed so a later attempt retries. Evicted pending loads are cancelled and resolved, and closed viewers release their image DOM.
- `visible-images.js` previously unobserved/re-observed every pending catalog image when any subtree child was removed, including tooltip/SVG text. It now unregisters only detached images, ignores text-only removals, and refreshes all pending visibility only for relevant modal/pane visibility changes. Queued work is cancelled while the document is hidden.
- `popup-backdrop.js` previously ran geometry reads and scanned/inserted panel aura children after any subtree mutation. The shared static glass material no longer needs those dimensions or aura children. The helper now updates only the loaded icon CSS source, ignores unrelated child/image changes, and cancels queued work when the modal closes or the document hides. No scroll or resize callback remains.

`popup-backdrop.js` is coordinated with the popup paint agent's static rim styling. Deploy that styling with the helper, preserving the separate `.glass-motion` rim inserted by the existing material helper. No custom canvas snapshot is necessary; the static image/material can be reused by the browser without repeated JavaScript geometry calculations.

## Verification

`node test_popup_media.cjs` passes:

- Shared exact-URL cache reuse, bounded eviction, asynchronous decode and failed-load retry.
- Backdrop source changes with no layout geometry reads; irrelevant text/image events do not schedule work.
- Hidden/closed queued animation frames cancel.
- Lazy image cleanup affects detached images only, not the entire catalog after unrelated DOM changes.

All three JavaScript files pass `node --check`. These are semantic/observer-count checks, not a measured FPS improvement. Full popup scrolling and navigation verification remains part of the integrated site rollout.

## Deployment files

- `host/site/visible-images.js`
- `host/site/screenshot-viewer.js`
- `host/site/popup-backdrop.js`

Update corresponding asset hashes in the live document when deployed. All three were copied from the actual live owning files before editing; no other agent's source was replaced.
