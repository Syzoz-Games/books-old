# Canonical IAP range integration

Implemented locally on 2026-12-03. No production migration or deployment performed.

## One authoritative value

The IAP flag and optional published purchase-range label now belong together in `game_commerce` as `iap` and nullable `iap_range`. Google Play field 20 supplies both. A verified absent label means false plus a cleared range. A failed/unverified listing supplies neither. Generic catalog writes require an observed flag when a range is supplied; explicit false/null flags cannot retain a contradictory range. True with an unknown range remains valid.

APK input currently maps its source using `in_app_products ?? null`, so null does not distinguish absent/unverified from verified no-IAP. The APK adapter therefore changes the canonical pair only for a nonempty supplied label. Null, empty or whitespace labels preserve both values. A stale APK observation cannot update the range separately after the core catalog clock rejects its commerce change. APK enrichment no longer writes `apk_details.iap_range`.

`v2_apk_read()` retains its compatibility range output, sourced from `game_commerce`. The detail API adds the canonical range using a single primary-key query, including for Play-only games with no APK row. Card/list views and payloads are unchanged. The popup prioritizes the canonical range and never falls back to an old APK price when a canonical IAP flag exists. True with unknown range displays “Available”; false/unknown suppresses the range.

## Deployment order

1. Back up the old `apk_details` range values/schema.
2. Apply `host/iap-range-schema.sql` (additive column only).
3. Run `host/iap-range-copy.php` in bounded chunks. Pass its returned `after` cursor to the next invocation until `done:true`. It copies only enabled, nonempty valid legacy ranges into empty canonical values and never overwrites a canonical replacement. **Complete this one-time copy before enabling the new range writers; do not rerun it after newer observations have deliberately cleared a range.**
4. Deploy the shared catalog writer, Play adapter/parser, APK writer, mobile/detail readers and popup changes together. Do not widen the card projection.
5. Verify canonical/legacy migration parity for enabled source rows, false/unknown suppression, newer observations and live popup behavior. Shared writers now ensure explicit false flags clear any migrated range.
6. After verification/backup, run the separate `host/iap-range-drop-legacy.sql` to remove the old column. It is never invoked by the additive/copy script.

## Verification

- Play parser pair/verified-absence regression passes alongside current parser/contact tests.
- `host/iap-range-contract-test.php` passed against connection-local TEMPORARY schemas only. It exercises actual canonical/APK writers, compatibility reader and bounded migration: true/range, true/unknown, false/clear, missing/preserve, stale APK rejection, fresh APK pair, unknown APK preservation, no second stored write, migration cursors, disabled/unknown exclusion and canonical-value preservation.
- Popup regression checks canonical range precedence, explicit canonical unknown vs stale APK text, false suppression, and a Play-only game with no APK details.
- Existing chart tests and JS/PHP syntax checks passed.

Source dependencies copied into the repo: `host/apk-write.php` was previously host-only. `host/mobile-read.php` supplies `v2_iap_range_read()` used by `detail-read.php`. Deployment must include both.
