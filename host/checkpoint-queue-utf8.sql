-- Explicit conversion for queues created before the schema declared UTF-8.
-- Binary identity hashes and ASCII lease-token collation remain unchanged.
ALTER TABLE pipeline_checkpoint_queue
 MODIFY payload MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
 MODIFY receipt MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
 DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
