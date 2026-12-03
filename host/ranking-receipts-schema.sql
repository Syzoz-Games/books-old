CREATE TABLE IF NOT EXISTS pipeline_ranking_receipts (
 cycle_id BIGINT UNSIGNED NOT NULL,
 list VARCHAR(32) NOT NULL,
 payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 receipt TEXT NOT NULL,
 PRIMARY KEY(cycle_id,list)
) ENGINE=InnoDB;
