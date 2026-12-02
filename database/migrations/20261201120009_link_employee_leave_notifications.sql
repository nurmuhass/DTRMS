ALTER TABLE notification_events ADD COLUMN employee_leave_id BIGINT UNSIGNED NULL,
 ADD FOREIGN KEY (employee_leave_id) REFERENCES employee_leave_requests(id);
