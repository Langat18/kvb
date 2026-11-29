-- Who registered a person on their behalf, and why. NULL for people who registered themselves.
ALTER TABLE registrations
    ADD COLUMN IF NOT EXISTS registered_by_staff_id INTEGER REFERENCES staff(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS staff_note VARCHAR(200);

CREATE INDEX IF NOT EXISTS idx_registrations_registered_by_staff ON registrations (registered_by_staff_id)
    WHERE registered_by_staff_id IS NOT NULL;
