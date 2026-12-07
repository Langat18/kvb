-- Virtual attendees missing from the provider's sheet stay suspended after the check until staff decide;
-- a note says why a number PMS holds could not be registered. Safe to run twice.
BEGIN;

ALTER TABLE provider_upload_rows ADD COLUMN IF NOT EXISTS pms_note VARCHAR(160);

CREATE TABLE IF NOT EXISTS provider_suspensions (
    event_id     BIGINT      NOT NULL REFERENCES events(id) ON DELETE CASCADE,
    reg_no       VARCHAR(10) NOT NULL,
    upload_id    BIGINT      REFERENCES provider_uploads(id) ON DELETE SET NULL,
    created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
    released_by  INTEGER     REFERENCES staff(id) ON DELETE SET NULL,
    released_at  TIMESTAMPTZ,
    release_note VARCHAR(300),
    PRIMARY KEY (event_id, reg_no),
    CONSTRAINT chk_provider_suspension_release CHECK (released_at IS NULL OR length(btrim(COALESCE(release_note, ''))) > 0)
);

DO $$
DECLARE
    app_role text;
BEGIN
    FOR app_role IN
        SELECT rolname FROM pg_roles
        WHERE rolcanlogin AND NOT rolsuper AND rolname <> current_user
          AND has_table_privilege(rolname, 'events', 'INSERT')
    LOOP
        EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON provider_suspensions TO %I', app_role);
    END LOOP;
END $$;

COMMIT;
