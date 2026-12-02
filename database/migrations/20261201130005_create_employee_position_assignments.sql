CREATE TABLE employee_position_assignments (
 user_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 position_id BIGINT UNSIGNED NOT NULL,
 changed_by BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(500) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (user_id,effective_from),
 INDEX employee_position_staff (position_id,user_id,effective_from),
 FOREIGN KEY (user_id) REFERENCES users(id),
 FOREIGN KEY (position_id) REFERENCES employee_positions(id),
 FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
