CREATE TABLE IF NOT EXISTS release_backfill_runs (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 state VARCHAR(16) NOT NULL DEFAULT 'active',
 created_at BIGINT UNSIGNED NOT NULL,
 completed_at BIGINT UNSIGNED NULL,
 max_game_id BIGINT UNSIGNED NOT NULL,
 total BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS release_backfill_items (
 run_id BIGINT UNSIGNED NOT NULL,
 game_id BIGINT UNSIGNED NOT NULL,
 worker_slot TINYINT UNSIGNED NOT NULL,
 state VARCHAR(16) NOT NULL DEFAULT 'pending',
 reason VARCHAR(64) NULL,
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 next_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
 lease_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 lease_until BIGINT UNSIGNED NULL,
 result_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 checked_at BIGINT UNSIGNED NULL,
 PRIMARY KEY(run_id,game_id),
 KEY release_ready(run_id,worker_slot,state,next_at,game_id),
 KEY release_leased(run_id,worker_slot,state,lease_until),
 KEY release_token(run_id,lease_token)
) ENGINE=InnoDB;
