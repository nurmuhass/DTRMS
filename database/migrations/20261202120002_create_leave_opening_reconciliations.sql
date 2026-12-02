CREATE TABLE employee_leave_opening_reconciliations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 leave_year SMALLINT UNSIGNED NOT NULL,
 verification_id BIGINT UNSIGNED NOT NULL,
 original_annual SMALLINT UNSIGNED NULL,
 reconciled_annual SMALLINT UNSIGNED NOT NULL,
 reason VARCHAR(500) NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (user_id,leave_year) REFERENCES employee_leave_years(user_id,leave_year),
 FOREIGN KEY (verification_id) REFERENCES employee_classification_verifications(id),
 FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
