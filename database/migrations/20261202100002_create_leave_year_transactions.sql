CREATE TABLE employee_leave_year_transactions (
 history_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
 leave_year SMALLINT UNSIGNED NOT NULL, leave_type VARCHAR(32) NOT NULL,
 reserved_delta SMALLINT NOT NULL, approved_delta SMALLINT NOT NULL,
 PRIMARY KEY(history_id,leave_year,leave_type), INDEX(user_id,leave_year,leave_type),
 FOREIGN KEY(history_id) REFERENCES employee_leave_history(id),
 FOREIGN KEY(user_id,leave_year) REFERENCES employee_leave_years(user_id,leave_year)
) ENGINE=InnoDB;
