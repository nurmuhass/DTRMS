CREATE TABLE employee_leave_year_days (
 request_id BIGINT UNSIGNED NOT NULL,
 leave_year SMALLINT UNSIGNED NOT NULL,
 workdays SMALLINT UNSIGNED NOT NULL,
 PRIMARY KEY (request_id,leave_year),
 FOREIGN KEY (request_id) REFERENCES employee_leave_requests(id),
 CHECK (workdays>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
