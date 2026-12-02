INSERT INTO employee_leave_policy_versions(code,effective_from,rules)
 SELECT code,'1000-01-01',JSON_OBJECT('senior_days',senior_days,'intermediate_days',intermediate_days,'junior_days',junior_days,
 'consumes_balance',consumes_balance,'document_required',document_required,'max_workdays',max_workdays,
 'max_months',max_months,'allowance',allowance,'internal_review',internal_review,'eligible_grades',CAST(eligible_grades AS CHAR))
 FROM employee_leave_policies;
