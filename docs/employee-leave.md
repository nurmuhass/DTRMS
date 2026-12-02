# Employee leave management

Employees open **Leave Management** from the sidebar to apply, review annual and casual balances, and track submitted applications. The application takes identity, position, department, and supervisor from the account. Select a leave type and dates to preview the working days. Submit after reviewing the displayed details. Working days exclude Saturday, Sunday, and organization-wide or department holidays. A request spanning December and January reserves days against each calendar year separately.

## Routing

- Staff requests go to the active assigned supervisor, the department HOD, HR, Internal Control when required, then HR final processing. The department primary supervisor serves as the reporting supervisor where the account has no separate assignment.
- Employees who supervise staff go directly to their department HOD. Account role, direct assignments, and department primary or backup assignments establish supervision.
- Employees designated as HOD on an active department go directly to HR. Organizational assignments determine the route independently of the portal role. A requester cannot act on their own application.
- If a required reviewer is missing, the application reports the missing configuration and sends a deduplicated HR notification. HR can restart pending approvals after updating reporting assignments. The change and earlier decisions remain in history.
- Corrections resume from the returning stage when dates, leave type, and routing are unchanged. Material changes restart approval. Internal Control requests clarification from HR.

The employee can see HR approval, Internal Control completion, and final processing separately. Attachments are private and access follows the application. Both the submitted version and previous decisions remain recorded. Existing HR-registered leave remains in its original module. The employee view also shows earlier records for that account.

## Entitlements and compliance

HR manages category, eligible leave types, entitlement amounts, documents, maximum duration, allowance eligibility, and Internal Control review. Configure **Leave entitlement category** on organizational accounts. Initial annual entitlements are 20 days for management and senior employees, 15 for intermediate employees, and 10 for junior employees. Casual leave starts at five days for each category. Existing accounts initially use Junior pending HR classification. Maternity initially allows two calendar months, and the earlier maternity/paternity category remains available.

Employee requests reserve entitlement while awaiting approval or correction. Rejection and cancellation release the reservation. Corrected dates replace the reservation in the same transaction. The employee lock serializes requests and balance changes. Existing approved HR-registered annual and casual leave is included in balances. The final-processing step checks for conflicting approved leave and creates the approved compliance record. Cancellation updates that record and refreshes affected weekly results. Paid annual leave requires payment reconciliation before cancellation.

Annual allowance is tracked after final processing and starts as **Not yet paid**. Authorized HR staff can record a verified payment date and reference or remarks. The system keeps the officer and action time. Tracking uses a separate permission and does not connect to payroll.

## Deployment

Back up the database and private leave attachment directory. Pause the notification worker and apply the twelve migrations beginning with `20261201120001` before activating the application files. The migration adds the Internal Control role and its review permission. HR Managers with account provisioning permission can create Internal Control accounts. Provision an active reviewer, configure HODs and reporting supervisors, then confirm employee categories and leave policies. Keep `LEAVE_STORAGE_DIR` configured outside the web root and retain that directory in backup and recovery procedures.

The existing notification worker delivers leave email when SMTP is enabled. Where grants are table- or column-specific, review runtime access to the new leave tables, `users.leave_grade`, and `notification_events.employee_leave_id`. Policy editing needs update access to the policy table. Workflow operations use the existing staff leave and audit grants. No additional scheduled task is needed.

For managed positions, effective dates, and allowance amount snapshots, see [Position and Leave Policy Management](employee-positions.md).

## Calendar-year balances and annual payment register

DTRMS opens January–December records through the notification worker. An advance application creates a projected opening record, and the worker fixes the opening terms when the year starts. Leave reservations, releases, and final approvals append year-specific transactions. Existing applications and approval history stay accessible. Current usage also includes eligible earlier HR-registered leave. Carry-forward and overdraft default to zero. HR may schedule a capped carry-forward of unused prior-year base entitlement and authorize a limited overdraft. Optional proration weights calendar days after hire and the position terms effective during those days, rounding down to whole working days.

The allowance register has one record per employee and leave year. The first finalized eligible annual application designates the record. Payment permission is required to record a reference, date, and remarks or to authorize an amount adjustment before settlement. Later portions point to the designated application. Existing application and payment rows are preserved. A paid record does not initiate a transfer. Annual allowances always require Internal Control checking.

The leave preview distinguishes calendar days from working days, using the existing organization and department holiday calendar. HR can schedule application-date windows, rename leave types, and change their existing effective rules. Filing windows use the policy effective on the application date. Maternity keeps its two-calendar-month default limit and uses eligible working days for its count. The compliance calculation continues to exclude each scheduled date at most once. Reports filed for approved leave dates are retained and flagged for HR.

Apply the migrations beginning with `20261202100001` before enabling the updated PHP files and notification worker. Where the database grants are table-specific, the worker needs to read leave, policy and position records and write leave-year opening records. The web identity needs access to the new year, transaction, conflict and allowance tables. Review the migration backup before deploying. The existing scheduler command continues to run the jobs.
