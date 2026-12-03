# Release fallback / history review — 2026-12-03

Read-only review of the proposed policy: confirmed Google Play release → earliest saved chart observation → verified update date when chart history is unavailable. No runtime edits, deployment, database writes or workflow changes performed by this audit.

## Confirmed safeguards

- `host/play-release-policy.php` resolves confirmed `store_release_ts` before any chart/update fallback and never writes a fallback into that confirmed source column. Its materialized result uses `games.release_ts` plus distinct `release_basis='recorded'`/`'update'`; existing catalog reads need no history scan.
- `host/history-write.php:27` rejects stale revisions and treats identical replay as a no-op before touching the anchor. It captures the minimum prior/incoming observation before same-day replacement or whole-history replacement, and writes the anchor after inserting/updating the state row. A zero install total is still an observation.
- The monotonic anchor survives nonempty weekly replacement and same-day consolidation. A newly imported earlier valid observation can move it earlier. Future/invalid dates are rejected by the existing shared validator (read-only remote inspection of `/home/syzondmr/apkpure-explorer/install-history.php`).
- Read-only live index inspection confirmed `install_samples` has primary key `(game_id, observed_at)` and `install_history_state` has primary key `(game_id)`. The first-observation lookup is an indexed single-game range, not a catalog scan.
- Live `EXPLAIN` for the backfill query at cursors 0, 500000 and 1200000 selected `PRIMARY` range access with `Using where`, no filesort. The limit bounds matching rows/transactions, not a hard execution-time guarantee in a sparse range.
- Read-only remote `transactions.php` inspection confirmed per-transaction retries for MySQL/MariaDB errors 1205/1213, up to three retries. `mobile-metrics-update.php` preserves confirmed release values when a subsequent observation omits or returns null for release; accepted newer confirmed dates take precedence.

## Findings sent to implementer

1. **Backfill cache invalidation:** the initial `play-release-policy-backfill.php` directly calls the resolver and commits changed `games.release_ts` values, but bypasses the normal update-envelope generation advance. Invalidate catalog cached ordering/details once per bounded changed chunk, without triggering a full grouping rebuild. The live generation helper is explicit; a data commit alone is insufficient evidence of cache freshness.
2. **Explicit empty history replacement:** the existing validator allows `mode='replace', points=[]`. The initial monotonic anchor would survive this operation and continue displaying a recorded date despite no remaining chart, whereas the user requested update fallback when no chart exists. Distinguish an intentional empty clear from ordinary nonempty retention/compaction. Add an explicit test and document the chosen behavior; do not erase the first-observation anchor during ordinary weekly retention.
3. **Deployment lock bounds:** install the additive anchor column and extended enum before installing consumers. Use a bounded metadata-lock timeout; verify the intended online/instant algorithm instead of allowing an unexpected blocking table copy. The initial anchor `ADD COLUMN` did not specify algorithm/lock limits.

## Required integration checks

The initial `play-release-policy-test.php` manually simulated retention. Exercise the actual `v2_history_receive()` path in isolated tables for merge, nonempty replace/compaction, explicit empty replace, stale/equal revision replay, earlier import, and rollback. Confirm a newly obtained real release supersedes a recorded fallback and remains stable after subsequent missing-release observations. Verify a backfill changed row invalidates the catalog cache and a no-op chunk does not advance it.

This review does not prove that the provider release-date parser is correct. The user’s Hey Duggee screenshot supplies a confirmed July 29, 2016 release; a separate parser investigation must explain why the worker missed it. A fallback must not conceal that defect.

## Follow-up review of final candidate

- Backfill now wraps a bounded chunk in one transaction and calls `v2_advance_catalog_generation(false, false)` only when a release value changed. The actual-script regression passed twice, confirming one invalidation for a changed chunk and none for the idempotent second run.
- History-only uploads also invalidate correctly through the existing public `v2_apply_update_envelope(kind='history')` boundary: `saved_games > 0` makes `v2_update_result_changed()` true and the catalog generation commits atomically with data. Read-only live PHP caller search found direct runtime history calls only inside the envelope's Play/Steam batch adapters; remaining direct callers were tests. Do not expose `v2_history_receive()` as a new public entrypoint without the envelope.
- Explicit empty replacement now clears the anchor; the resolver chooses the verified update or resets obsolete recorded provenance to unknown. Nonempty retention continues preserving the earliest observation. `play-release-history-test.php` now exercises the actual history writer and existing validator for zero baseline, same-day merge, weekly replace, equal/stale fencing, explicit clear, new history after clear, and confirmed-source preservation.
- Confirmed legacy rows with `release_basis='store'` and a positive `release_ts` are preserved even when `store_release_ts` is null. This prevents a fallback downgrade of older confirmed data.
- Candidate DDL now sets both lock timeouts to five seconds, requests `ALGORITHM=INSTANT, LOCK=NONE` for the anchor and `ALGORITHM=INPLACE, LOCK=NONE` for the enum. Read-only live schema at review time remained `enum('store','first_build','catalog','unknown','update')` with no anchor; appending `recorded` matches that order. Apply schema before consumers. No DDL was performed by this audit.

No new blocker found in the reviewed history/cache path. Provider parsing, live schema deployment and the full production repair remain parent-owned verification work.
