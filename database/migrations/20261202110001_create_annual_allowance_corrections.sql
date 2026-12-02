CREATE TABLE employee_annual_allowance_corrections (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL, leave_year SMALLINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL, previous_amount DECIMAL(14,2) NULL, corrected_amount DECIMAL(14,2) NOT NULL,
 reason VARCHAR(500) NOT NULL, recorded_by BIGINT UNSIGNED NOT NULL,
 recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX allowance_correction_effective (user_id,leave_year,effective_from,id),
 CHECK (corrected_amount>=0),
 FOREIGN KEY (user_id,leave_year) REFERENCES employee_annual_allowances(user_id,leave_year),
 FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
