INSERT INTO employee_leave_policies
 (code,label,senior_days,intermediate_days,junior_days,consumes_balance,max_months,allowance)
 VALUES ('annual','Annual leave',20,15,10,TRUE,NULL,TRUE),('casual','Casual leave',5,5,5,TRUE,NULL,FALSE),
 ('sick','Sick leave',NULL,NULL,NULL,FALSE,NULL,FALSE),('maternity','Maternity leave',NULL,NULL,NULL,FALSE,2,FALSE),
 ('parental','Maternity/paternity leave (existing category)',NULL,NULL,NULL,FALSE,NULL,FALSE),
 ('official_assignment','Official assignment',NULL,NULL,NULL,FALSE,NULL,FALSE),('other','Other approved leave',NULL,NULL,NULL,FALSE,NULL,FALSE);
