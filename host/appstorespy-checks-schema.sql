CREATE TABLE IF NOT EXISTS play_appstorespy_checks (
 game_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 worker_slot TINYINT UNSIGNED NOT NULL,
 state VARCHAR(12) NOT NULL,
 reason VARCHAR(40) NOT NULL,
 checked_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
 retry_after_cycle BIGINT UNSIGNED NOT NULL DEFAULT 0,
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 KEY retry_slot(state,worker_slot,retry_after_cycle,game_id)
) ENGINE=InnoDB;
