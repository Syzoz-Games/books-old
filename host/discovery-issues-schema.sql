CREATE TABLE IF NOT EXISTS pipeline_discovery_issues (
 provider VARCHAR(16) NOT NULL,
 package VARCHAR(250) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 retry_slot TINYINT UNSIGNED NOT NULL,
 last_cycle BIGINT UNSIGNED NOT NULL,
 code VARCHAR(40) NOT NULL,
 first_seen BIGINT UNSIGNED NOT NULL,
 last_seen BIGINT UNSIGNED NOT NULL,
 attempts INT UNSIGNED NOT NULL DEFAULT 1,
 evidence TEXT NOT NULL,
 PRIMARY KEY(provider,package),
 KEY retry_due(provider,retry_slot,last_cycle,package)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS pipeline_discovery_retry_receipts (
 cycle_id BIGINT UNSIGNED NOT NULL,
 provider VARCHAR(16) NOT NULL,
 payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 receipt TEXT NOT NULL,
 PRIMARY KEY(cycle_id,provider,payload_hash)
) ENGINE=InnoDB;
