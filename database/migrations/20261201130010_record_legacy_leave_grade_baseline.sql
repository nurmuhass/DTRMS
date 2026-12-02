INSERT INTO employee_legacy_leave_grades(user_id,effective_from,grade)
 SELECT id,'1000-01-01',leave_grade FROM users;
