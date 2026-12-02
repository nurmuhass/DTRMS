ALTER TABLE employee_leave_policies ADD COLUMN eligible_grades SET('senior','intermediate','junior')
 NOT NULL DEFAULT 'senior,intermediate,junior';
