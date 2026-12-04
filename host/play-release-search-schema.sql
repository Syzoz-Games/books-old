CREATE TABLE IF NOT EXISTS play_release_search (
 game_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 worker_slot TINYINT UNSIGNED NOT NULL,
 region_version VARCHAR(32) NOT NULL,
 listing_revision VARCHAR(100) NOT NULL,
 next_region SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 retry_after_cycle BIGINT UNSIGNED NOT NULL DEFAULT 0,
 completed_at BIGINT UNSIGNED DEFAULT NULL,
 last_checked_at BIGINT UNSIGNED DEFAULT NULL,
 KEY due_search(worker_slot,completed_at,retry_after_cycle,next_region)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS play_release_search_receipts (
 cycle_id BIGINT UNSIGNED NOT NULL,
 payload_hash CHAR(64) CHARACTER SET ascii NOT NULL,
 receipt TEXT NOT NULL,
 PRIMARY KEY(cycle_id,payload_hash)
) ENGINE=InnoDB;
