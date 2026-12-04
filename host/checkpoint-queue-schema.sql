-- Private operational queue. Upload credentials are never stored in this table.
CREATE TABLE IF NOT EXISTS pipeline_checkpoint_queue (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 request_key BINARY(32) NOT NULL,
 payload_hash BINARY(32) NOT NULL,
 cycle_id BIGINT UNSIGNED NOT NULL,
 provider VARCHAR(16) NOT NULL,
 payload MEDIUMTEXT NOT NULL,
 state VARCHAR(16) NOT NULL DEFAULT 'queued',
 lease_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 lease_until BIGINT UNSIGNED NULL,
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 accepted_at BIGINT UNSIGNED NOT NULL,
 completed_at BIGINT UNSIGNED NULL,
 receipt MEDIUMTEXT NULL,
 UNIQUE KEY request_identity(request_key),
 KEY ready_queue(state,lease_until,id),
 KEY cycle_queue(cycle_id,provider,state),
 KEY completed_queue(state,completed_at,id)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
