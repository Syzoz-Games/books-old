# Google Play country fallback

GitHub collectors own all provider requests. The host only validates and saves their observations.

- Start with US. If unavailable or missing installs, try the remaining configured storefronts in `host/play-release-regions.json` (225 total).
- A valid foreign listing supplies metadata and correctly scoped ratings. Missing installs may be supplemented from a later storefront with their own observation timestamp, preserving other valid listing fields.
- Only explicit, identity-matched not-found replies across every configured storefront authorize removal. HTTP errors, malformed replies, throttling, and deadlines do not.
- Recent partial absence checks resume through the collection journal and subsequent host-exported assignments. Evidence expires after 24 hours. A fresh US response is always requested.
- Discovery uses the same fallback while continuing to reject verified non-game listings. Deferred discovery checks retain their evidence for later cycles.
- Removal updates availability only; saved install/rating values and historical chart readings remain. Later successful listing observations can restore live status. Existing original release dates remain frozen.
- The host rejects incomplete removal proofs and stale evidence. Country rating filters and display honor the selected storefront rather than labelling every canonical rating US.

Tests cover provider failures, complete/incomplete removal proofs, supplemental installs, journal and next-cycle resume, stale replays, relisting, country filters, and rollback-only database fixtures.
