CREATE SQL SECURITY INVOKER VIEW effective_staff_supervisors AS
 SELECT a.current_staff_id AS staff_id,a.supervisor_id FROM supervisor_assignments a WHERE a.current_staff_id IS NOT NULL
 UNION DISTINCT
 SELECT u.id,a.supervisor_id FROM users u JOIN roles r ON r.id=u.role_id AND r.code='staff'
 JOIN departments d ON d.id=u.department_id AND d.is_active
 JOIN department_supervisors a ON a.department_id=d.id AND a.ended_at IS NULL
 WHERE u.id<>a.supervisor_id;
