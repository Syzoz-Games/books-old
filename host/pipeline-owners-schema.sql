CREATE TABLE IF NOT EXISTS pipeline_owner_runs (
 cycle_id BIGINT UNSIGNED PRIMARY KEY,
 next_page INT UNSIGNED NOT NULL DEFAULT 0,
 state VARCHAR(16) NOT NULL DEFAULT 'pending',
 source_cycle BIGINT UNSIGNED NULL,
 completed_at BIGINT UNSIGNED NULL,
 first_observed_at BIGINT UNSIGNED NULL,
 reserved_at BIGINT UNSIGNED NULL,
 last_identity_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 observed_rows BIGINT UNSIGNED NOT NULL DEFAULT 0,
 updated_rows BIGINT UNSIGNED NOT NULL DEFAULT 0,
 unknown_rows BIGINT UNSIGNED NOT NULL DEFAULT 0,
 invalid_rows BIGINT UNSIGNED NOT NULL DEFAULT 0,
 last_page INT UNSIGNED NULL,
 last_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 last_receipt TEXT NULL
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS pipeline_source_limits (
 source VARCHAR(32) PRIMARY KEY,
 next_request_at BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;
INSERT IGNORE INTO pipeline_source_limits(source) VALUES('steamspy_all');

ALTER TABLE pipeline_owner_runs ADD COLUMN IF NOT EXISTS first_observed_at BIGINT UNSIGNED NULL, ADD COLUMN IF NOT EXISTS reserved_at BIGINT UNSIGNED NULL, ADD COLUMN IF NOT EXISTS last_identity_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL;
