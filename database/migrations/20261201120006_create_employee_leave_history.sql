CREATE TABLE employee_leave_history (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 request_id BIGINT UNSIGNED NOT NULL,
 revision INT UNSIGNED NOT NULL,
 request_version INT UNSIGNED NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 stage VARCHAR(24) NOT NULL,
 action VARCHAR(24) NOT NULL,
 comments TEXT NULL,
 snapshot JSON NULL,
 acted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE (request_id,request_version),
 FOREIGN KEY (request_id) REFERENCES employee_leave_requests(id),
 FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
