ALTER TABLE notification_events
    ADD COLUMN schedule_week DATE NULL,
    ADD INDEX idx_notification_schedule_reminders (user_id, type, schedule_week);
