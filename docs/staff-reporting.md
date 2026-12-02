# Staff portal and daily reporting

## Enable the staff portal

Back up the database and apply the pending migrations with the setup identity. The upgrade gives existing reports stable legacy reference numbers and preserves any previously recorded submission timestamp.

```powershell
php bin/migrate.php
```

The existing `staff_workspace` permission grants access to the portal. Users need a staff ID and an active department to save a report. They also need an active supervisor assignment to submit it. HR manages these from the [HR portal](hr-management.md).

Extend the web database identity’s grants in addition to those in the installation and HR guides.

| Table | Additional access |
| --- | --- |
| `daily_reports` | `SELECT`, `INSERT`, and `UPDATE` on the report’s editable fields, status, submission timestamps, and lock version. Keep the owner and reference immutable through the web update. |
| `report_revisions` | `SELECT` and `INSERT` |
| `report_approvals` | `SELECT` |

The setup identity needs `ALTER` and `UPDATE` for the migration and backfill. The web identity should have read access to `users.future_reports_through` through its existing user read grant.

## Report lifecycle

Staff can open **Staff dashboard**, **My reports**, or **New daily report**. A partial draft can be saved with a valid date. Submission requires a work description, key achievement, challenges, and the declaration. Earlier reporting dates require a manually entered end time unless the system already recorded it on a previous submission. Staff name, staff ID, and department come from the authenticated account. Each reporting date can have one report per staff member.

A submitted report becomes read-only while it awaits supervisor or HR review. A returned report can be corrected and resubmitted with the same reporting date. Saving corrections keeps it in Returned status. Each submission creates an immutable snapshot of the identity, department, times, and work fields in the same transaction as the status change. The report keeps its reference and first submission time. Review decisions remain linked to the revision the reviewer saw. Legacy rows with missing historical fields display what was recorded.

The staff dashboard sums recorded work duration from the latest submitted snapshot per reporting date in the current month. Historical recorded durations remain visible. Unsubmitted changes are excluded. Authorized entry corrections update current durations while the original submission snapshots retain their recorded values.

## Configure exceptions

A future reporting date is rejected unless the account has an explicit date limit in `users.future_reports_through`. An authorized database operator can set the inclusive limit for an individual staff account after institutional approval and clear it by setting it to `NULL`. Staff and HR screens cannot change this field.

## Test

Run the [integration suite](installation.md#run-the-authentication-suite) on a freshly migrated and seeded disposable database. The suite exercises drafts, validation, duplicate and ownership checks, stale edit protection, submission locking, report history, returns and resubmission, date exceptions, and cross-midnight handling. Supervisor and HR decisions are supplied as fixtures so their comments and status changes can be verified from the staff portal.

```powershell
php tests/authentication.php http://127.0.0.1:8080 --require-excel
```


## System-recorded entry and department supervisors

Opening **New daily report** records the application server time. The first save keeps that timestamp with the report, including when the selected report date is earlier. The displayed time uses the configured organization timezone (Africa/Lagos by default). HR reviewers with decision permission can correct the displayed entry time with a reason. The original timestamp remains in the report and each correction is audited.

Same-day submissions use the server's Africa/Lagos time for Time Ended. Before 5:00 p.m. Lagos time, staff must explain the early submission in Additional information. For a previous date, staff supply an explanation and an end time for the historical day. Review pages and individual exports show the timing classification and explanation. The explanation records context and does not grant approval.

The application calculates duration when the recorded start and end belong to the report date. A historical submission opened on a later day shows duration as unavailable. New reports do not infer an overnight shift from a cross-midnight draft. A return or resubmission preserves an already recorded automatic end, the first submission, and the original opening time. Late backdated reports remain auditable as actual submissions. Legacy dates use the configured reporting deadline for new backdated reports, and flexible dates retain the Sunday cutoff.

Apply `20261201100001_add_report_submission_timing.sql` before deploying the updated report code. It adds nullable timing columns and leaves existing timing values untouched. Where privileges are column-specific, allow the web account to read and write the new columns.

HR Managers assign a primary and backups on the department edit page. Current staff-specific assignments continue to work alongside department assignments. A primary or backup can review reports within their current scope. Each decision records the actual supervisor. Supervisors may leave a separate private note to HR, including on a return. HR final approval still requires a supervisor approval for the current submission.

Apply the eight migrations beginning with `20261130130001` in order before switching the web application and notification worker to this release. The new submission guards are installed before the old guards are retired. Rollout requires the migration account to manage views and triggers. Where grants are table-specific, runtime accounts also need the required reads on the new view and its base tables. The web account needs insert and update access to department supervisor assignments.
