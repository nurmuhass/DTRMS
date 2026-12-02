# Flexible weekly scheduling

The rollout starts on the Monday after the migration's UTC date. Earlier dates retain the previous schedule and deadline rules. The old fixed schedule records, daily reports and approvals are retained. The application runs weekly dates and deadlines in APP_TIMEZONE, which defaults to Africa/Lagos.

## Staff and manager workflow

Open **My Weekly Work Schedule** before the reporting week begins. Select any three distinct eligible dates between Monday and Sunday. A draft does not establish obligations. Confirm the selection to establish the schedule. The server enforces the lock from Monday at 00:00, even when the scheduled worker has yet to mark the row locked. An authorized HR user or supervisor can correct a late or missing schedule.

Use **HR → Weekly schedules** to review selections, correct them, record an unlock or cancel a schedule. Each HR action requires a reason. An HR unlock keeps staff editing blocked on weeks that have started. The audit records previous and new dates and identifies submitted reports on any removed dates. Report records remain unchanged.

The holiday calendar blocks dates from new selections. If a holiday is announced after confirmation, HR can correct the weekly selection with an audit reason. The original schedule is retained in the schedule audit.

## Compliance and leave

The Sunday deadline includes the entire 11:59 p.m. minute in the configured timezone. Before then, full expected and outstanding counts are visible. Only selected dates before today count as already due. The closed week counts any remaining qualifying-date shortfalls as missed. Late and off-schedule reports remain visible in actual submissions. A report satisfies only its own selected date and must have been first submitted by the Sunday deadline. Drafts and cancellations do not count. Returned reports retain submitted status and require correction.

An approved leave or absence exemption applies only to its selected date. Monthly totals use the reporting or selected date within the month, even when the week crosses months. The HR page distinguishes missing schedules from confirmed schedules with missing reports. A missing schedule leaves expectations unset; a confirmed schedule with zero expectations displays N/A for compliance.

The worker appends a final result after the deadline. Authorized schedule changes and approved leave or absence decisions affecting a closed week recalculate the result and keep prior versions. Open a staff member in Submission Monitoring to view the final-result history. Individual period exports include selected dates, adjusted expectations, approvals and exemptions. Monthly departmental figures use the same flexible-date calculation.

## Deployment

Apply all five 202611192300 migrations. These create weekly schedules, their selected dates, versioned final results, an activation setting and a schedule-scoped audit view. The audit view's definer requires persistent SELECT access to its projected audit columns. The web identity needs SELECT, INSERT and UPDATE on staff_weekly_schedules, SELECT/INSERT/DELETE on staff_weekly_schedule_days, SELECT/INSERT on staff_weekly_compliance_history and SELECT on weekly_schedule_audit. The worker needs SELECT on all three tables, UPDATE on the schedule header, SELECT/INSERT on result history, and the existing audit and notification privileges. User row locking requires the existing account locking privileges.

Keep bin/notifications-worker.php running each minute through Cron or Windows Task Scheduler. It locks started schedules, records final results and, when reminders are enabled, queues missing-schedule, selected-date and weekly-deadline reminders. Approval reminders, mail retry, deduplication and delivery auditing use the existing notification engine.

When reminders are enabled, the worker checks for an unconfirmed schedule for the upcoming week on Friday, Saturday, and Sunday at or after the configured reminder time in Africa/Lagos. Each day sends at most one reminder per staff member and target week. A draft is still missing. The existing started-week reminder remains a fallback if the worker missed all three advance reminders. In-app and enabled email reminders link to the specific week. Pending reminder email is skipped if the schedule has since been confirmed. HR can filter **Staff Submission Monitoring** by week and select **Schedule Not Submitted**.

Apply `20261201100002_add_reminder_target_week.sql` before updating the worker and web code. It adds the nullable target week to notification events and indexes lookups by recipient, type and target week. Where grants are column-specific, grant the worker insert and read access to it and the web account read access. Use the existing reminder enabled, reminder time and email settings.


## Managing a schedule on behalf of staff

Open **Manage weekly schedules** from the HR or supervisor dashboard. Search by staff name or ID, then select a staff member and reporting week. HR Managers need organizational management access. HR Officers need the explicit `manage_staff_weekly_schedules` permission. Supervisors need their workspace and the new permission, and their staff list is limited to active staff under their current supervision. HR can still approve, cancel, or record unlock authorization. Supervisors can save corrections with a reason.

Authorized corrections confirm the updated dates immediately. A started week stays locked. The staff dashboard and compliance views read the updated schedule from the database. Confirmed schedules still require three eligible dates. Approved leave and absence exemptions separately adjust the expected reports. If a submitted report falls on a removed date, the report and approval history are retained. HR receives a review notice linked to the schedule history.

Apply the three migrations beginning with `20261130140001` before switching the application and existing notification worker to this release. The supervisor grant is also included in the database seeds for fresh installs. The HR Officer grant is optional in role management. In-app notices use the existing queue. Email follows the existing SMTP configuration and uses the same worker. No new scheduled task is needed.

## Departmental schedule overviews

The supervisor dashboard shows staff assigned directly or covered through a department primary or backup assignment. HR Managers with organization management and HR Officers with weekly schedule management can filter staff by department, week or duty date. Supervisor results use current active coverage. HR can also see inactive accounts, which are labelled. Both dashboards link to the existing individual schedule and history.

The overview uses confirmed flexible schedules and the historical fixed calendar where applicable. Draft and cancelled flexible schedules appear as missing. Approved leave and absence are shown on their recorded dates without exposing their reasons or supporting documents. The overview reads directly from the database on every request.

Apply `20261201110001_add_staff_job_title.sql` before activating the updated application. It adds an optional Position field to the HR account form. Staff without a recorded position display Position unavailable. Avatars use initials because accounts carry no profile photos. Where database grants are column-specific, the web account requires SELECT, INSERT and UPDATE access to users.job_title.
