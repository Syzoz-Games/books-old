-- Additive listing-scoped public contacts. No duplicate name, publisher URL or inferred account type.
ALTER TABLE play_details
 ADD COLUMN IF NOT EXISTS website TEXT NULL,
 ADD COLUMN IF NOT EXISTS support_email VARCHAR(320) NULL,
 ADD COLUMN IF NOT EXISTS developer_email VARCHAR(320) NULL,
 ADD COLUMN IF NOT EXISTS phone TEXT NULL,
 ADD COLUMN IF NOT EXISTS address TEXT NULL,
 ADD COLUMN IF NOT EXISTS contacts_checked_at BIGINT UNSIGNED NULL;
