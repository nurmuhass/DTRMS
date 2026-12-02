INSERT INTO permissions(code,description) VALUES ('manage_staff_weekly_schedules','Manage weekly schedules within authorized staff scope')
ON DUPLICATE KEY UPDATE description=permissions.description;
