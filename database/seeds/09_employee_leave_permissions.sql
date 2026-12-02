INSERT IGNORE INTO role_permissions (role_id,permission_id)
SELECT r.id,p.id FROM roles r CROSS JOIN permissions p
WHERE (r.code IN ('hr_manager','hr_officer') AND p.code='employee_leave_hr')
    OR (r.code='hr_manager' AND p.code='employee_leave_payment')
    OR (r.code='internal_control' AND p.code IN ('portal_access','employee_leave_control'));
