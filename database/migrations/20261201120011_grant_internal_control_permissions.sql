INSERT INTO role_permissions(role_id,permission_id)
 SELECT r.id,p.id FROM roles r CROSS JOIN permissions p
 WHERE r.code='internal_control' AND p.code IN ('portal_access','employee_leave_control');
