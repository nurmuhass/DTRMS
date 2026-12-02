CREATE TABLE employee_leave_report_conflicts (
 leave_id BIGINT UNSIGNED NOT NULL,report_id BIGINT UNSIGNED NOT NULL,flagged_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(leave_id,report_id), FOREIGN KEY(leave_id) REFERENCES staff_leaves(id), FOREIGN KEY(report_id) REFERENCES daily_reports(id)
) ENGINE=InnoDB;
