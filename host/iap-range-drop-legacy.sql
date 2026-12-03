-- Separate final cleanup: run ONLY after canonical range copy, writer/reader
-- deployment, parity/stale-write/UI verification, and a backup of old values.
-- This file is deliberately not invoked by the additive migration/copy.
ALTER TABLE apk_details DROP COLUMN IF EXISTS iap_range;
