ALTER TABLE notification_events ADD COLUMN absence_id BIGINT UNSIGNED NULL,
    ADD FOREIGN KEY (absence_id) REFERENCES staff_absence_requests(id);
