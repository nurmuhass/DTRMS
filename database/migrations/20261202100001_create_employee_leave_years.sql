CREATE TABLE employee_leave_years (
 user_id BIGINT UNSIGNED NOT NULL, leave_year SMALLINT UNSIGNED NOT NULL,
 opening_annual SMALLINT UNSIGNED NULL, opening_casual SMALLINT UNSIGNED NULL,
 opening_position JSON NULL, finalized_at TIMESTAMP NULL, recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(user_id,leave_year), FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB;
