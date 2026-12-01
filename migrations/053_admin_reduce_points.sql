-- The Admin role holds every permission, including the new Reduce Points.
BEGIN;

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r, permissions p
WHERE r.item_key = 'admin' AND p.item_key = 'reduce_points'
ON CONFLICT DO NOTHING;

COMMIT;
