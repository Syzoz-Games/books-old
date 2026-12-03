CREATE TABLE IF NOT EXISTS pipeline_runs (
 cycle_id BIGINT UNSIGNED NOT NULL,
 provider VARCHAR(16) NOT NULL,
 ticket_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 expected_sha CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 run_id VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NULL,
 run_attempt INT UNSIGNED NOT NULL DEFAULT 0,
 dispatched_at BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY(cycle_id,provider)
) ENGINE=InnoDB;
