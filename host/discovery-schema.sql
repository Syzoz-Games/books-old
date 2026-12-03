CREATE TABLE IF NOT EXISTS pipeline_discovery_plans (
 cycle_id BIGINT UNSIGNED NOT NULL,
 provider VARCHAR(16) NOT NULL,
 manifest TEXT NOT NULL,
 manifest_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 page_count INT UNSIGNED NOT NULL,
 PRIMARY KEY(cycle_id,provider)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS pipeline_discovery_pages (
 cycle_id BIGINT UNSIGNED NOT NULL,
 provider VARCHAR(16) NOT NULL,
 page_number INT UNSIGNED NOT NULL,
 content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 total_items INT UNSIGNED NOT NULL,
 packages TEXT NULL,
 processed INT UNSIGNED NOT NULL DEFAULT 0,
 last_package VARCHAR(250) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
 last_offset INT UNSIGNED NULL,
 last_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 last_receipt TEXT NULL,
 PRIMARY KEY(cycle_id,provider,page_number)
) ENGINE=InnoDB;

ALTER TABLE pipeline_discovery_pages ADD COLUMN IF NOT EXISTS packages TEXT NULL AFTER total_items;
