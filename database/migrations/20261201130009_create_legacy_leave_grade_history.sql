CREATE TABLE employee_legacy_leave_grades (
 user_id BIGINT UNSIGNED NOT NULL,
 effective_from DATE NOT NULL,
 grade ENUM('senior','intermediate','junior') NOT NULL,
 PRIMARY KEY (user_id,effective_from),
 FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
