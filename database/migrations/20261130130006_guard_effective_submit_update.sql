CREATE TRIGGER daily_reports_guard_effective_submit_update
BEFORE UPDATE ON daily_reports FOR EACH ROW
BEGIN
    IF NEW.status = 'submitted' AND (OLD.status <> 'submitted' OR OLD.staff_id <> NEW.staff_id) AND NOT EXISTS (
        SELECT 1 FROM effective_staff_supervisors a
        JOIN users u ON u.id = a.supervisor_id AND u.is_active
        JOIN roles r ON r.id = u.role_id AND r.code = 'supervisor'
        WHERE a.staff_id = NEW.staff_id AND a.supervisor_id <> NEW.staff_id
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An active supervisor assignment is required before submission.';
    END IF;
END;
