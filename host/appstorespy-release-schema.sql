-- Provenance only: games.store_release_ts remains the authoritative timestamp.
-- A separate keyed table avoids rebuilding the large indexed games table.
CREATE TABLE IF NOT EXISTS play_release_sources (
 game_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 source VARCHAR(24) NOT NULL
) ENGINE=InnoDB;
