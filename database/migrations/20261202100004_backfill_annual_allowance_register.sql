INSERT INTO employee_annual_allowances(user_id,leave_year,request_id,amount,position_terms,status,payment_date,payment_reference,recorded_by)
SELECT user_id,yr,id,allowance_amount,position_snapshot,payment_status,payment_date,LEFT(payment_reference,250),payment_updated_by
FROM (
 SELECT l.*,COALESCE(allowance_year,YEAR(start_date)) AS yr,ROW_NUMBER() OVER (
  PARTITION BY user_id,COALESCE(allowance_year,YEAR(start_date))
  ORDER BY (payment_status='paid') DESC,(stage='processed') DESC,id
 ) AS priority
 FROM employee_leave_requests l WHERE type_code='annual' AND allowance AND payment_status IS NOT NULL
 AND (stage='processed' OR payment_status='paid')
) candidates WHERE priority=1;
