CREATE TABLE employee_classification_verifications (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 grade ENUM('senior','intermediate','junior') NOT NULL,
 position_id BIGINT UNSIGNED NULL,
 position_version_from DATE NULL,
 position_assigned_from DATE NULL,
 annual_days SMALLINT UNSIGNED NOT NULL,
 allowance_amount DECIMAL(14,2) NOT NULL,
 verified_by BIGINT UNSIGNED NOT NULL,
 verified_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 reason VARCHAR(500) NOT NULL,
 INDEX employee_classification_history (user_id,effective_from,id),
 CHECK (allowance_amount>=0 AND annual_days<=366),
 FOREIGN KEY (user_id) REFERENCES users(id),
 FOREIGN KEY (verified_by) REFERENCES users(id),
 FOREIGN KEY (position_id,position_version_from) REFERENCES employee_position_versions(position_id,effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
