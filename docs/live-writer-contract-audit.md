# Live provider-to-writer contract verification

2026-12-03. No production catalog data, control state, persistent schema, workflows or deployment changed by this audit.

## Confirmed defect and correction

The real Steam probe for an upcoming game returned a verified `coming_soon: true` without an exact release date. The canonical batch adapter previously invoked release updates only when **both** `coming_soon` and `release_ts` existed, so this observation could leave a new upcoming game marked released.

`host/steam-catalog-write.php` now passes a verified upcoming/released flag even when the date is absent. `host/steam-release-write.php` updates status under its existing observation clock while preserving the saved date/provenance if `release_ts` is absent. An explicit null still clears a date; collector code must reserve this for a deliberate verified clear, not an unknown/unparseable source date. The new Steam supplemental parser omits unknown dates. Stale observations remain rejected. Owner-estimate reconciliation remains in the same transaction.

## Actual writer tests

`host/writer-sparse-contract-test.php` creates connection-local TEMPORARY tables using the current schema, omits foreign keys only from those temporary copies, and rolls back all fixture writes. It does not modify real catalog rows. Tests exercise the actual full Steam batch adapter, canonical release helper, and Play worker/metric helpers:

- Existing exact date retained when upcoming status changes without a date.
- Existing exact date retained when a game becomes released without a new date.
- New undated upcoming game remains upcoming with no invented date.
- Explicit null date clear, retained provenance for absent date, and rejection of stale release observations.
- Verified null Play install display clears a stale `5+` label while preserving exact install count zero.
- Absent install-display field preserves its previous value.

The independently fetched actual Steam payload for AppIDs 570, 620 and 1949260 was then applied through the same full writer inside TEMPORARY tables. All three were created, metadata/details/metrics/releases saved; no canonical writes escaped the fixture. The payload was an ephemeral probe artifact, not committed source.

Remote results: full fixture PASS; three-real-payload batch PASS; both modified PHP runtime files lint PASS.

## Deployment dependency

Deploy both `steam-catalog-write.php` and `steam-release-write.php` to `/home/syzondmr/catalog-migration/`. The latter was previously host-only and has now been copied into version control for this change. No deployment was performed by this audit.
