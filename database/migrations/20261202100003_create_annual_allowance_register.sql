CREATE TABLE employee_annual_allowances (
 user_id BIGINT UNSIGNED NOT NULL, leave_year SMALLINT UNSIGNED NOT NULL,
 request_id BIGINT UNSIGNED NOT NULL, amount DECIMAL(14,2) NULL, position_terms JSON NULL,
 status ENUM('outstanding','paid') NOT NULL,
 payment_date DATE NULL, payment_reference VARCHAR(250) NULL, remarks TEXT NULL,
 recorded_by BIGINT UNSIGNED NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY(user_id,leave_year), UNIQUE(request_id), CHECK(amount IS NULL OR amount>=0),
 FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(request_id) REFERENCES employee_leave_requests(id),
 FOREIGN KEY(recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;
