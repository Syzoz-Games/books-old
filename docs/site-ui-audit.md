# Catalog UI audit — 2026-12-03

Inspected current live CSS/JS over SSH and the signed-in catalog in Chrome at the normal desktop viewport and390px width. Developer header remains compact on desktop and stacks without horizontal overflow on narrow screens. Back/notify controls have existing8px inset adjustment; listing-status dropdown already shares the raised action finish. Game and screenshot dialogs already share the dark3px backdrop rule. No wholesale layout rewrite was needed.

## Candidate changes

Only `host/site/developer-store.css` changed:

- Active popup pages previously retained `will-change:transform` continuously. Scope that compositor hint to `dialog.popup-sliding` so stationary pages need not reserve an animation layer. Existing navigation JS adds the class before its animation frame and removes it at completion. This is an allocation improvement, not a measured frame-rate claim.
- Light-mode developer links, account-type badge and live/removed counts used dark-theme pale colors on white. Scoped overrides now reuse existing blue/green/red theme tokens. Normal dark colors are unchanged.

## Verification

Chrome local fixture with the actual candidate stylesheet: stationary computed `will-change=auto`; sliding=`transform`. Light contact/live/removed computed colors `#215dbc`, `#176940`, `#ab2626`; dark computed colors retain `#a8c9f6`, `#81dfb1`, `#eaa0ad`. Visual inspection passed. Browser override reset, temporary tabs closed, localserver stopped. No production deployment.

## Rollout

Live `index.php` serves `index.html`; CSS asset versions use first12characters of SHA256. Update developer-store.css from `39c88b0cabaa` to `40d71d80942b` when deploying the candidate. No JS or other CSS dependency added. Other agents own app/chart changes and parent owns combined asset-version rollout.

## Post-deployment verification

Parent deployed the combined release; live Chrome verified asset hashes (`developer-store.css40d71d80942b`, `app.js87ac78676b09`, `install-chart.js92b1b2f5ff72`, `game-details.js2ffe04aff997`). Normal Mobile view showed100cards; Removed showed858,514matches with100removedcards. COGNOSPHERE developer dialog showed16games/13live/3removed; pane width and scrollWidth both1178px, stationary will-change auto. Dota2 showed4.0rating in bothcard/detail,2,842,702reviews, emptyDailyreviews chart correctly saysWaiting for first upload, Totalreviews switch,10unique screenshotURLs. No console errors or repeated hide/reload observed during the short inspection (not a concurrent-load or long-duration test). Restored original Mobile/All/emptysearch/sort and closed temporarytab.

Existing usability issue observed: a hover screenshot preview can overlap the Listingstatus control and intercept clicks until the pointer moves away. This was not caused by the CSS release. Root notified; no additional change made in this verification pass.

## Follow-up: preview intercepting listing controls

Staged `host/site/card-preview.css` from live, with one scoped rule raising `.explorer-page .results-head .results-right` to relative z-index 46 above preview z-index 45. Preview remains interactive; its previous/next controls rule out disabling pointer events. No position, dimensions, animation, or filter state changes.

Read-only live DOM inspection confirmed toolbar ancestors have no transform, isolation or z-index stacking context. Local browser overlap fixture using original preview CSS reproduced hit testing on preview over the Listing status button. Candidate hit testing reached Listing status; clicking opened options, and Next screenshot still advanced the counter. This is a bounded fixture test; production deployment and live post-deployment verification remain root-owned.
