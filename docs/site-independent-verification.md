# Independent site verification — 2026-12-03

Scope: normal chart browsing, bounded live checks, candidate frontend race regressions. No product code, deployment, administrator controls, collector changes, bulk queries, or load tests were performed by this verifier. Ordinary detail opening can invoke the site's existing on-demand provider refresh; no explicit refresh action was requested.

## Live browser evidence

Used a separate authenticated Chrome audit tab while the Google Play pipeline was processing catalog updates. Observed these flows over approximately four minutes:

- Initial Mobile grid rendered 100 results; switching to Table retained the result set.
- Searching `com.king.candycrushsaga` returned two matching saved identities. Selecting Removed reduced the list to the removed Candy Crush entry, retaining its previously saved APK-scoped rating of 4.2. The live Candy Crush Saga entry remained separately identified with a US rating of 4.6.
- Candy Crush Saga details loaded; screenshots opened, moved to the next pair (3–4 / 18), and closed back into the details. Closing details preserved the filtered table.
- Switching to Steam and searching `steam:570` rendered matching rows. Dota 2 details loaded with an explicitly estimated owner-range tooltip and saved-public-snapshot metadata.
- Returning to Grid, clearing the search, and selecting Next rendered page 2 / 2,031 and Showing 101–200.
- Captured browser console error/warning collections were empty at the sampled checkpoints. No unsolicited hide/reload cycle appeared during these interactions.

This is bounded observation, not proof of all browsing combinations or future behavior. Timing was not instrumented in this browser pass; the latency agent owns measured response-time evidence. Responsive styling is independently owned by the polish agent.

## Authentication boundary check

Unauthenticated GETs to both `api.php?action=games` and the actual catalog route `catalog-api.php?route=games` returned HTTP 401 with `login_required: true`, JSON content type, no-store/no-cache response policy, and a Secure/HttpOnly/SameSite=Strict session cookie. No authenticated tokens or cookie values were recorded in this report. This proves these sampled reads reject anonymous access; it is not a comprehensive security audit or CSRF mutation test.

## Added executable regressions

`test_site_navigation_races.cjs` extracts and executes the actual candidate functions in an isolated DOM/request fixture:

- A stale first-page success cannot overwrite the latest second-page result.
- A stale request failure cannot replace successful current results with an error.
- A failure of the current request remains visible and clears the loading state.
- Concurrent identical catalog requests share one API operation.
- Changing the query aborts the earlier operation, removes pending entries, and caches only the new result.

Also independently reviewed and executed `test_site_request_races.cjs` from the request agent. Its assertions cover ordinary database revisions retaining visible rows, cache insertion under the response's revision, rejecting obsolete response-cache insertion, and preserving explicit canonical zero-review/null-score changes. The code changes distinguish missing fields from explicit null canonical values; they do not reinterpret a missing provider reading as zero.

## Results

Passed:

- `node test_site_navigation_races.cjs`
- `node test_site_request_races.cjs`
- `node test_site_lifecycle.cjs`
- `node test_chart_reviews.cjs`

No additional product defect was independently reproduced beyond the request agent's stale-score/cache-revision findings. Candidate source tests passed; the newly changed candidate app.js was not deployed or browser-verified by this agent. A post-deployment check remains the parent agent's responsibility.

## Post-deployment browser verification

After the parent deployed the combined chart fixes on December 3, a fresh Chrome chart tab passed a bounded follow-up:

- Mobile / Lowest rating loaded populated results beginning with 1.0-rated games, without an API error.
- Removed filtering retained the saved 4.2 APK rating for Candy Crush and displayed the correct singular count.
- At a temporary 390 × 844 viewport, the full wordmark and three header controls fitted without overlap; filter controls remained within the viewport. The override was reset afterward.
- Returning to All, opening Candy Crush Saga, advancing screenshots from 1–2 / 18 to 3–4 / 18, closing both overlays, and switching to Table preserved the filtered result set.
- Captured warning/error logs remained empty. No unsolicited disappearing/reloading cycle appeared during the approximately four-minute pass.

The explicit zero-review/null-score case remains verified by executable regressions rather than a freshly identified live zero-review example. Normal detail opening triggered its existing provider refresh, visible through the updated checked time; no administrator action was taken. These results supersede the previous paragraph's pre-deployment verification limitation, but remain bounded smoke coverage rather than exhaustive testing.
