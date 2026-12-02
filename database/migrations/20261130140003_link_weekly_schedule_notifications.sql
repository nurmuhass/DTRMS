ALTER TABLE notification_events ADD COLUMN weekly_schedule_id BIGINT UNSIGNED NULL,
 ADD FOREIGN KEY (weekly_schedule_id) REFERENCES staff_weekly_schedules(id);
