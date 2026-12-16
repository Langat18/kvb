-- Points taken back from PMS: one reversal record per send, with who, when and why.
-- A send whose reversal PMS accepted is marked retracted. Safe to run twice.
BEGIN;

ALTER TABLE pms_points_sends DROP CONSTRAINT IF EXISTS pms_points_sends_status_check;
ALTER TABLE pms_points_sends ADD CONSTRAINT pms_points_sends_status_check
    CHECK (status IN ('pending', 'sent', 'failed', 'uncertain', 'retracted'));

CREATE TABLE IF NOT EXISTS pms_points_retractions (
    id              BIGSERIAL PRIMARY KEY,
    send_id         BIGINT       NOT NULL REFERENCES pms_points_sends(id) ON DELETE CASCADE,
    event_id        INTEGER      NOT NULL REFERENCES events(id) ON DELETE CASCADE,
    reg_no          VARCHAR(30)  NOT NULL,
    pms_reg_no      VARCHAR(30)  NOT NULL,
    activity_number VARCHAR(40)  NOT NULL,
    cpd_points      NUMERIC(6,2) NOT NULL,
    cpd_hours       NUMERIC(6,2) NOT NULL,
    status          VARCHAR(12)  NOT NULL CHECK (status IN ('pending', 'sent', 'failed', 'uncertain')),
    response        TEXT,
    reason          VARCHAR(300) NOT NULL CHECK (length(btrim(reason)) >= 5),
    batch_ref       VARCHAR(40)  NOT NULL,
    retracted_by    INTEGER,
    created_at      TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at      TIMESTAMPTZ  NOT NULL DEFAULT now()
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_pms_retractions_live ON pms_points_retractions (send_id) WHERE status <> 'failed';
CREATE INDEX IF NOT EXISTS idx_pms_retractions_event ON pms_points_retractions (event_id);

DO $$
DECLARE
    app_role text;
BEGIN
    FOR app_role IN
        SELECT rolname FROM pg_roles
        WHERE rolcanlogin AND NOT rolsuper AND rolname <> current_user
          AND has_table_privilege(rolname, 'events', 'INSERT')
    LOOP
        EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON pms_points_retractions TO %I', app_role);
        EXECUTE format('GRANT USAGE, SELECT ON SEQUENCE pms_points_retractions_id_seq TO %I', app_role);
    END LOOP;
END $$;

COMMIT;
