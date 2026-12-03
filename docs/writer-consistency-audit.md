# Canonical writer audit — 2026-12-03

Candidate fixes, not deployed by this audit agent:

- `mobile-metrics-update.php`: verified zero rating count clears the previous score as one observation and updates both clocks. A late zero cannot split a newer score/count pair. Positive score with zero count rejects as inconsistent. Play install observations set source `google_play`, clear old estimate bounds and mark the count non-estimated; new Play ratings clear obsolete market aggregation metadata.
- `steam-catalog-write.php`: successful listing observations mark availability live using the independent availability clock. Older observations cannot undo a newer removal; verified later listings restore live. Availability changes also participate in cache-generation change detection.
- `steam-detail-write.php`: exact duplicate screenshot URLs are deduplicated before storage. Explicit empty full description clears saved text; an absent full-description field preserves saved text. A detail observation older than the canonical metadata clock cannot overwrite newer shared artwork. Description freshness remains independent.

## Validation

`writer-consistency-test.php` passed against staged canonical code in a rolled-back transaction: explicit zero and stale observations, install provenance, removed-game metric preservation, successful Steam listing/relisting, duplicate screenshot storage, empty-description replacement, and stale artwork protection. No fixture persisted.

Existing staged `play-worker-patch-test.php`, `release-fallback-test.php`, and `steam-worker-test.php` also passed after these changes, including atomic receipts, sparse media preservation, daily review history and release fallback precedence. PHP lint passed for the new writer files.

The existing release-update fallback implementation was retained: `release_basis=update` is separate from the verified store release. The parser/source agents own upstream field interpretation and eligibility decisions. Generic Steam lookup failures are not evidence of removal and were not reclassified here.

## Remaining limits

This is a bounded behavioral audit, not proof that all provider payloads or all catalog rows are correct. Optional source fields remain absent when the source cannot supply them. Partial positive-count observations without a score retain the previous independently timestamped score; that behavior predates this audit and needs a documented UI/source policy if the old score belongs to a different provider. No unsupported score is synthesized.

## Shared facet write optimization

`mobile-write.php` now exposes `v2_resolve_facet_ids`: deterministic label lookup reads existing IDs without exclusive updates, inserts only missing labels, and uses a current shared read after insert to handle a concurrent insertion under repeatable-read isolation. `catalog-record-write.php` and `steam-detail-write.php` share it. Store facet positions preserve the provider's original order. Equivalent dictionary IDs are deduplicated in relations.

`v2_replace_game_facets` compares the existing facet-ID set before deletion/reinsertion and skips unchanged relations. The rollback test verifies reversed input order does not rewrite the same set, while initial relationships are created correctly.

The concurrency audit agent separately exercised the actual helper in isolated tables: 60 logical workers over eight connections, 120 transactions, 20 existing and five new shared labels, alternating input order. It reported exactly 25 unique dictionary IDs, all 6,000 expected effects/replays, 0.535 seconds and 2 MiB peak per worker. This is not a whole-catalog load guarantee; rare new-label transaction conflicts remain handled by the existing bounded retry wrapper.

Final staged `writer-consistency-test.php`, `steam-worker-test.php`, and `release-fallback-test.php` passed after the latest pipeline issue schema was installed. Writer files are frozen for parent integration. Added deployment dependencies are `mobile-metrics-update.php`, `steam-detail-write.php`, and `catalog-record-write.php`; deploy their shared `mobile-write.php` helper before callers.
