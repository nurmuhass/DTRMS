INSERT INTO employee_position_versions(position_id,effective_from,name,grade,annual_days,allowance_amount,is_active,reason)
 SELECT p.id,'1000-01-01',s.name,s.grade,s.days,s.amount,TRUE,'Initial organizational position policy'
 FROM employee_positions p JOIN (
 SELECT 'senior_manager' AS code,'Senior Manager' AS name,'senior' AS grade,20 AS days,154212.50 AS amount
 UNION ALL SELECT 'manager','Manager','senior',20,77212.50
 UNION ALL SELECT 'deputy_manager','Deputy Manager','senior',20,66806.38
 UNION ALL SELECT 'assistant_manager','Assistant Manager','intermediate',15,61781.25
 UNION ALL SELECT 'principal_officer','Principal Officer','intermediate',15,52421.88
 UNION ALL SELECT 'senior_officer','Senior Officer','intermediate',15,47343.75
 UNION ALL SELECT 'officer_i','Officer I','intermediate',15,31500.00
 UNION ALL SELECT 'officer_ii','Officer II','intermediate',15,25171.88
 UNION ALL SELECT 'principal_clerk','Principal Clerk','junior',10,18890.63
 UNION ALL SELECT 'office_clerk','Office Clerk','junior',10,14154.25
 UNION ALL SELECT 'office_assistant','Office Assistant','junior',10,14154.25
 ) s ON s.code=p.code;
