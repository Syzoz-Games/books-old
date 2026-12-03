-- Fail fast on metadata/row locks; never silently fall back to a table copy.
SET SESSION lock_wait_timeout=5;
SET SESSION innodb_lock_wait_timeout=5;
-- Run before installing the history/release writers. Additive, no data deletion.
ALTER TABLE install_history_state ADD COLUMN IF NOT EXISTS first_observed_at BIGINT UNSIGNED NULL, ALGORITHM=INSTANT, LOCK=NONE;
ALTER TABLE games MODIFY release_basis ENUM('store','first_build','catalog','unknown','update','recorded') NOT NULL DEFAULT 'unknown', ALGORITHM=INPLACE, LOCK=NONE;
