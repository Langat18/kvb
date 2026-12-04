-- What PMS said about a number in the provider's sheet that matched nobody registered for the event.
-- Safe to run twice.
BEGIN;

ALTER TABLE provider_upload_rows ADD COLUMN IF NOT EXISTS pms_status VARCHAR(10);
ALTER TABLE provider_upload_rows ADD COLUMN IF NOT EXISTS pms_reg_no VARCHAR(10);
ALTER TABLE provider_upload_rows ADD COLUMN IF NOT EXISTS pms_name   VARCHAR(120);

ALTER TABLE provider_upload_rows DROP CONSTRAINT IF EXISTS chk_provider_rows_pms_status;
ALTER TABLE provider_upload_rows ADD CONSTRAINT chk_provider_rows_pms_status CHECK (pms_status IS NULL OR pms_status IN ('found', 'not_found', 'ambiguous', 'review'));

COMMIT;
