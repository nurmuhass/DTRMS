ALTER TABLE daily_reports
    ADD COLUMN work_ended_at DATETIME NULL,
    ADD COLUMN submission_timing ENUM('normal','early','backdated','authorized_future') NULL;
