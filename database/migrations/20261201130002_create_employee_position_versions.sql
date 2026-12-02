CREATE TABLE employee_position_versions (
 position_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 name VARCHAR(120) NOT NULL,
 grade ENUM('senior','intermediate','junior') NOT NULL,
 annual_days SMALLINT UNSIGNED NOT NULL,
 allowance_amount DECIMAL(14,2) NOT NULL,
 is_active BOOLEAN NOT NULL,
 changed_by BIGINT UNSIGNED NULL,
 reason VARCHAR(500) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (position_id,effective_from),
 CHECK (allowance_amount>=0),
 FOREIGN KEY (position_id) REFERENCES employee_positions(id),
 FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
