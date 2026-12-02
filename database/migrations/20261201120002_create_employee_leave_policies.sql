CREATE TABLE employee_leave_policies (
 code VARCHAR(32) PRIMARY KEY,
 label VARCHAR(80) NOT NULL,
 senior_days SMALLINT UNSIGNED NULL,
 intermediate_days SMALLINT UNSIGNED NULL,
 junior_days SMALLINT UNSIGNED NULL,
 consumes_balance BOOLEAN NOT NULL DEFAULT FALSE,
 document_required BOOLEAN NOT NULL DEFAULT FALSE,
 max_workdays SMALLINT UNSIGNED NULL,
 max_months TINYINT UNSIGNED NULL,
 allowance BOOLEAN NOT NULL DEFAULT FALSE,
 internal_review BOOLEAN NOT NULL DEFAULT TRUE,
 CHECK (code='annual' OR allowance=FALSE),
 CHECK (consumes_balance=FALSE OR (senior_days IS NOT NULL AND intermediate_days IS NOT NULL AND junior_days IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
