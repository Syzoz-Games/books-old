# Minimal Play contact and IAP-range integration plan

Plan and local implementation notes; no schema migration, deployment or production data mutation. Inspected the current site helper, canonical writers/readers, and live Play projection on 2026-12-03.

## Recommendation

Use the existing `play_details` row for the five displayed contact values and a separate contact observation clock. Move the one existing IAP-range value from `apk_details` to `game_commerce`, where the canonical IAP flag already lives. Do not add content-rating, privacy-policy, or Android SDK columns for this change: the current UI does not display them, and the user asked to avoid unused fields.

### Contacts: one authoritative listing-scoped record

Add these nullable fields to `play_details`:

| DB/API field | Exact verified Play field mapping | Meaning |
|---|---|---|
| `website` | Field 70 `[0][5][2]` | Website published on this app's listing |
| `support_email` | Field 70 `[1][0]` | App/support contact; do not collapse into developer email |
| `developer_email` | Field 70 `[4][1][0]` | Published developer/legal contact |
| `phone` | Field 70 `[4][3]` | Published developer phone |
| `address` | Field 70 `[4][2][0]` | Published developer address; country remains derived for display |
| `contacts_checked_at` | Verified observation time | Independent of description and general metadata clocks |

`game_id` is already the primary key. Existing `games.developer` supplies the current name, `play_details.publisher_url` supplies the existing developer-page URL, and `games.package` supplies the source listing URL. Do not duplicate those fields in a second developer record.

These contacts must remain app/listing scoped. Apps under the same display-name developer may publish different support addresses; names are not a stable identity. A later account-directory normalization would require a reliable provider account ID and explicit separation of app-specific support contacts. Do not deduplicate by name or email now.

Do not store an authoritative `account_type` or `country` column. The current UI badge is explicitly *inferred from phone presence*, not a verified Google account classification. Recompute the existing labelled inference from the current contact record. Derive country from address as the UI already does.

Text bounds should match the current helper's contract (website/email validators; public text at most 2,000 characters). Phone can be a bounded text/string value rather than numeric. URLs may be HTTP or HTTPS because the existing published contact helper accepts both; this is distinct from HTTPS-only media URLs.

### Contact ownership and write contract

1. Add field **70** to the worker's requested projection. Field 69 is already requested for developer name/link.
2. A successfully verified, recognized contact structure supplies a `contacts` patch containing the five displayed nullable values. Explicit absent subfields in that complete structure clear old values. An absent/unrecognized whole contact observation preserves the previous record, rather than inventing an empty account.
3. Write contact changes in the existing game-update transaction, only when the incoming contact observation is newer than `contacts_checked_at`. Keep the clock separate: refreshing contacts must not mark descriptions fresh, and a site description refresh must not prevent a later contact-only update.
4. The site's on-demand contact fetch must use the **same parser/validator/write semantics and canonical contact writer**, not a separate authoritative JSON copy. Newer site observations can replace older worker observations and vice versa; failed/not-found responses preserve the last verified contacts.
5. `developer-info-lib.php` reads the canonical row first and returns its existing API shape. If missing/stale, its on-demand fetch may populate through that same writer. Return saved values with stale/source timing on a transient error rather than replacing a verified record with `status:unknown`.
6. Removed games retain their last verified contact information. A removal observation is not evidence that all contacts should be cleared.

### Existing developer cache transition

Today `developer_public_info()` wraps the whole fetch in `ads_cached('developer-info-v2:'+package, 86400, ...)`. `ads_cached()` delegates to `v2_provider_cached()`, whose `provider_cache` row has only hashed key, expiry, and JSON payload. It caches unknown responses for 300 seconds, and old expired entries can be deleted. It is not durable canonical storage.

Recommended transition: remove that developer-specific cache wrapper once canonical contact reads/writes are deployed. Preserve `provider_cache` for unrelated app-ads.txt and website caches. Existing developer cache entries may expire naturally or be removed by known key hashes after successful canonical write; they must no longer be read as authority. No whole-cache scan or deletion is needed.

Alternative, not recommended as the final design: have GitHub overwrite the same developer cache entry. It avoids schema changes but leaves expiry, failure-overwrites, last-known retention, and clock ordering unresolved, so it cannot support the user's durable all-fields requirement reliably.

## IAP range: move the existing value, do not create a second copy

Current state:

- `game_commerce.iap` is the canonical flag.
- `apk_details.iap_range` is the sole stored range text.
- Play field **20** is already requested and parsed only as a boolean. Its label is the published purchase-range text when supplied.
- `v2_apk_read()` reads the old range; `gameDetailView()` can display that range even after a newer Play IAP flag update.

Recommended authoritative field: `game_commerce.iap_range`, nullable text using the existing bounded-string validation (at most 8,192 bytes) to preserve old valid values during migration. The source supplies a textual range/label, not product IDs or a complete price list.

Ownership rules:

- Verified Play field 20 with a nonempty label: set `iap=true` and the supplied range/label together.
- Verified absence of the requested nullable IAP label: set `iap=false` and clear range together.
- Missing/unverified whole listing: preserve both.
- Legacy APK enrichment may still update the canonical pair under the shared catalog observation clock; it must not update a second range column separately when the canonical metadata update was rejected as stale.
- A true flag without a known range is valid; UI displays `Available`, not fabricated prices. An explicit false flag always suppresses/clears any range.

Minimal coordinated migration sequence:

1. Add nullable `game_commerce.iap_range`.
2. Copy existing `apk_details.iap_range` for games with canonical IAP enabled, preserving text; do not copy contradictory old ranges for a false flag.
3. Update the shared catalog field contract, Play commerce adapter, APK adapter, canonical detail reader/view, and UI together. Card queries need only the IAP flag; do not add range text to high-volume card projections.
4. `v2_apk_read()` may retain a compatibility `iap_range` output field, but obtain it by joining `game_commerce`; no second stored value remains.
5. After verification and a backup, drop `apk_details.iap_range`. Keep `apk_details.checked_at` as the APK-enrichment clock; it is not an IAP-specific clock.

## Tests required before rollout

- Worker → canonical contacts → existing developer API output, including different support/developer emails.
- Site contact observation newer than worker, worker newer than site, equal replay, stale writer, and failed fetch preservation.
- Missing whole contacts preserves; explicit nullable website/email/phone removal clears; removed game retains last known contacts.
- Developer name or publisher URL change reads from the existing canonical fields without stale duplicated name/URL.
- Account badge remains explicitly inferred; absent contact observation does not fabricate Individual.
- IAP true/range, true/unknown range, false/clear, missing/preserve, stale APK versus newer Play, and migrated old range parity.
- Detail displays the canonical range for new Play-only games without requiring an `apk_details` row.
- No description writes/freshness changes; no content-rating/privacy/SDK storage introduced in this scoped change.
- Main card payload/query stays unchanged in size; single-game contact reads use the existing primary key.


## Local contacts implementation validation (2026-12-03)

- Additive `host/play-contacts-schema.sql` adds only five contacts and the independent observation clock to `play_details`. Existing developer name and publisher link remain canonical in their existing columns.
- `host/play-contacts.php` shares validation, timestamp ordering, nullable clear semantics, and the API projection. `host/play-worker-patch.php` writes contacts even when the independent core/description observations are newer.
- `host/site/developer-info-lib.php` reads canonical contacts first; fresh rows need no provider request. Refresh cache markers contain status only, and missing/malformed/failed responses preserve saved contacts. Removed games retain their last verified values.
- Local Python contract tests: 25 passed, including sparse/dense contacts, malformed optional fields, explicit clears and absent preservation.
- `php host/play-contacts-test.php --sqlite` passed independent clock, stale/equal rejection, canonical identity, separate app support addresses, nullable clear, removed retention, transaction rollback and description preservation.
- `php host/developer-contacts-api-test.php` passed fresh/no-fetch, failed/missing preservation, empty clear, concurrent worker win, status-only cache and surfaced programming error cases.
- A bounded current Minecraft Play projection supplied all five contact fields and passed both Python parsing and PHP validation; no values were logged.
- Deployment order: additive schema, canonical helper, worker validator/writer, developer API helper, then worker parser. No production migration or deployment was performed by this implementation task.
