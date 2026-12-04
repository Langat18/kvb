-- Provider attendance check: what a provider's attendance sheet said, kept apart from the points themselves.
BEGIN;

CREATE TABLE IF NOT EXISTS provider_uploads (
    id             BIGSERIAL    PRIMARY KEY,
    event_id       BIGINT       NOT NULL REFERENCES events(id) ON DELETE CASCADE,
    uploaded_by    INTEGER      REFERENCES staff(id) ON DELETE SET NULL,
    file_sha256    CHAR(64)     NOT NULL,
    file_name      VARCHAR(120) NOT NULL,
    sheet_code     VARCHAR(60)  NOT NULL,
    row_count      INTEGER      NOT NULL,
    rejected_count INTEGER      NOT NULL DEFAULT 0,
    created_at     TIMESTAMPTZ  NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_provider_uploads_event ON provider_uploads (event_id, created_at DESC);

CREATE TABLE IF NOT EXISTS provider_upload_rows (
    id           BIGSERIAL    PRIMARY KEY,
    upload_id    BIGINT       NOT NULL REFERENCES provider_uploads(id) ON DELETE CASCADE,
    row_no       INTEGER      NOT NULL,
    member_ref   VARCHAR(40)  NOT NULL,
    day_no       SMALLINT     NOT NULL CHECK (day_no BETWEEN 1 AND 31),
    file_points  NUMERIC(3,1) NOT NULL CHECK (file_points BETWEEN 0 AND 8),
    reg_no       VARCHAR(10),
    resolution   VARCHAR(8)   NOT NULL DEFAULT 'auto' CHECK (resolution IN ('auto', 'chosen', 'skipped'))
);

CREATE INDEX IF NOT EXISTS idx_provider_rows_upload ON provider_upload_rows (upload_id);

INSERT INTO permissions (item_key, label, description) VALUES
    ('verify_provider_points', 'Verify Provider Points', 'Upload a provider attendance sheet and compare it with the points held')
ON CONFLICT (item_key) DO NOTHING;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r, permissions p
WHERE r.item_key = 'admin' AND p.item_key = 'verify_provider_points'
ON CONFLICT DO NOTHING;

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
        EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON provider_uploads, provider_upload_rows TO %I', app_role);
        EXECUTE format('GRANT USAGE, SELECT ON SEQUENCE provider_uploads_id_seq, provider_upload_rows_id_seq TO %I', app_role);
    END LOOP;
END $$;

COMMIT;
