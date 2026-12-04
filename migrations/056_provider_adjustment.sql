-- A provider adjustment: a signed ledger entry that brings one person's day in line with the provider's sheet.
-- Safe to run twice.
BEGIN;

ALTER TABLE points_ledger ADD COLUMN IF NOT EXISTS provider_upload_id BIGINT REFERENCES provider_uploads(id) ON DELETE SET NULL;

ALTER TABLE points_ledger DROP CONSTRAINT IF EXISTS chk_points_ledger_kind;
ALTER TABLE points_ledger ADD CONSTRAINT chk_points_ledger_kind CHECK (
    (kind = 'attendance'          AND attendance_id IS NOT NULL AND bonus_date IS NULL)
 OR (kind = 'presenter_bonus'     AND attendance_id IS NULL AND bonus_date IS NOT NULL)
 OR (kind = 'manual_award'        AND attendance_id IS NULL AND bonus_date IS NOT NULL AND session_id IS NOT NULL)
 OR (kind = 'reduction'           AND attendance_id IS NULL AND bonus_date IS NOT NULL AND session_id IS NOT NULL AND points < 0)
 OR (kind = 'provider_adjustment' AND attendance_id IS NULL AND bonus_date IS NOT NULL AND points <> 0)
);

-- One adjustment per person per day for each uploaded sheet, so applying twice changes nothing.
CREATE UNIQUE INDEX IF NOT EXISTS uq_provider_adjustment_once
    ON points_ledger (provider_upload_id, reg_no, bonus_date)
    WHERE kind = 'provider_adjustment' AND provider_upload_id IS NOT NULL;

COMMIT;
