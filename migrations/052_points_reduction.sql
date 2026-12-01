-- Points reductions: a negative ledger entry that always names a session and a day.
-- Safe to run twice.
BEGIN;

ALTER TABLE points_ledger DROP CONSTRAINT IF EXISTS chk_points_ledger_kind;
ALTER TABLE points_ledger ADD CONSTRAINT chk_points_ledger_kind CHECK (
    (kind = 'attendance'     AND attendance_id IS NOT NULL AND bonus_date IS NULL)
 OR (kind = 'presenter_bonus' AND attendance_id IS NULL AND bonus_date IS NOT NULL)
 OR (kind = 'manual_award'   AND attendance_id IS NULL AND bonus_date IS NOT NULL AND session_id IS NOT NULL)
 OR (kind = 'reduction'      AND attendance_id IS NULL AND bonus_date IS NOT NULL AND session_id IS NOT NULL AND points < 0)
);

INSERT INTO permissions (item_key, label, description) VALUES
    ('reduce_points', 'Reduce Points', 'Take points away from an attendee for a session, with a reason')
ON CONFLICT (item_key) DO NOTHING;

COMMIT;
