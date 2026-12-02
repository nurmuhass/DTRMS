CREATE TABLE employee_leave_policy_versions (
 code VARCHAR(32) NOT NULL,
 effective_from DATE NOT NULL,
 rules JSON NOT NULL,
 changed_by BIGINT UNSIGNED NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(code,effective_from),
 FOREIGN KEY (code) REFERENCES employee_leave_policies(code),
 FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
