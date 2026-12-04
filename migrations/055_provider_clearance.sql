-- Virtual points are sent to PMS only after the provider's sheet has been checked, or the check has been waived with a reason.
BEGIN;

CREATE TABLE IF NOT EXISTS provider_clearances (
    event_id   BIGINT       PRIMARY KEY REFERENCES events(id) ON DELETE CASCADE,
    kind       VARCHAR(8)   NOT NULL CHECK (kind IN ('checked', 'waived')),
    upload_id  BIGINT       REFERENCES provider_uploads(id) ON DELETE SET NULL,
    cleared_by INTEGER      REFERENCES staff(id) ON DELETE SET NULL,
    note       VARCHAR(300) NOT NULL DEFAULT '',
    cleared_at TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT chk_provider_clearance_waiver_note CHECK (kind = 'checked' OR length(btrim(note)) > 0)
);

-- Hot-patch deploys run as the database owner, so give the application role access to what was just created.
DO $$
DECLARE
    app_role text;
BEGIN
    FOR app_role IN
        SELECT rolname FROM pg_roles
        WHERE rolcanlogin AND NOT rolsuper AND rolname <> current_user
          AND has_table_privilege(rolname, 'events', 'INSERT')
    LOOP
        EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON provider_clearances TO %I', app_role);
    END LOOP;
END $$;

COMMIT;
