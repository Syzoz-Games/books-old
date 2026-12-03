CREATE TABLE IF NOT EXISTS pipeline_observation_issues (
 provider VARCHAR(16) NOT NULL,
 game_id BIGINT UNSIGNED NOT NULL,
 cycle_id BIGINT UNSIGNED NOT NULL,
 code VARCHAR(40) NOT NULL,
 first_seen BIGINT UNSIGNED NOT NULL,
 last_seen BIGINT UNSIGNED NOT NULL,
 attempts INT UNSIGNED NOT NULL DEFAULT 1,
 evidence TEXT NOT NULL,
 PRIMARY KEY(provider,game_id),
 KEY cycle_issues(cycle_id,provider)
) ENGINE=InnoDB;
