ALTER TABLE employee_leave_requests
 ADD COLUMN position_snapshot JSON NULL,
 ADD COLUMN allowance_amount DECIMAL(14,2) NULL,
 ADD COLUMN allowance_year SMALLINT UNSIGNED NULL,
 ADD INDEX idx_employee_leave_allowance_year (user_id,allowance_year,payment_status),
 ADD CHECK (allowance_amount IS NULL OR (type_code='annual' AND allowance AND allowance_amount>=0));
