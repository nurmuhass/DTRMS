CREATE TABLE department_supervisors (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 department_id BIGINT UNSIGNED NOT NULL,
 supervisor_id BIGINT UNSIGNED NOT NULL,
 assignment_role ENUM('primary','backup') NOT NULL,
 started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 ended_at TIMESTAMP NULL,
 assigned_by BIGINT UNSIGNED NOT NULL,
 ended_by BIGINT UNSIGNED NULL,
 active_supervisor BIGINT UNSIGNED GENERATED ALWAYS AS (IF(ended_at IS NULL,supervisor_id,NULL)) STORED,
 active_primary BIGINT UNSIGNED GENERATED ALWAYS AS (IF(ended_at IS NULL AND assignment_role='primary',department_id,NULL)) STORED,
 UNIQUE (department_id,active_supervisor),
 UNIQUE (active_primary),
 INDEX (supervisor_id,ended_at,department_id),
 FOREIGN KEY (department_id) REFERENCES departments(id),
 FOREIGN KEY (supervisor_id) REFERENCES users(id),
 FOREIGN KEY (assigned_by) REFERENCES users(id),
 FOREIGN KEY (ended_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4;
