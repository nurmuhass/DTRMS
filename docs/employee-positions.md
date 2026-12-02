# Position and Leave Policy Management

Open **HR â†’ Positions and leave policy** to see the position catalog and staff grouped by position. The application includes the eleven organizational positions. Management and senior positions initially receive 20 working days, intermediate positions 15, and junior positions 10. Each position has a separate fixed annual allowance in naira. Position records carry no salary fields.

From the catalog, open a position to change its name, category, annual entitlement, allowance, or active status. Choose an effective date and record the reason. The catalog can show terms on a selected date. Earlier versions remain accessible.

From an HR staff profile, open **Position and entitlements** to view the employee's position, category, department, supervisor, HOD, annual entitlement, annual allowance, and casual entitlement. Choose a date and an active position to assign it. The assignment page keeps previous titles, effective dates, the responsible HR officer, and the reason. A deactivated position cannot be newly assigned from its effective date. Existing assignments retain the position until HR changes them.

## Effective dates

Position assignments, position terms, and leave policies use today's date or a future date. Each new version follows the previous effective date. Transactions record the change without backdating original entries. Existing accounts keep their legacy profiles and are left unassigned until HR confirms each position.

Annual leave for a managed employee uses the position entitlement in effect when the requested leave starts. The allowance amount is recorded on the application at submission. The system carries approved and reserved days forward within the same entitlement year when a position changes. It applies the new annual cap from the effective date without prorating it. The balance dashboard uses today's cap for the current year, the year-end cap for earlier years, and the opening cap for future years. Date-specific applications use each requested year's applicable terms.

In **Leave policy rules**, HR can schedule new casual leave entitlements, maternity duration, eligibility, documentation and other leave rules. Unassigned accounts use the effective annual policy for their existing category. Existing years use the earlier policy version. The starting casual entitlement is five days for every category.

## Annual allowance

The amount on a new annual leave application is the full position allowance. The number of leave days does not change that amount. HR can record a verified payment after final processing. Only one active paid allowance may be recorded for an employee per entitlement year, determined by the application's start date. The application and decision history retain the recorded amount, status, responsible officer, and payment details. New annual applications without a managed position have no calculated allowance and require HR review before payment can be recorded. Existing applications and payments keep their original records.

## Deployment

Back up the target database, then run `php bin/migrate.php` using the deployment identity before activating the updated application files. The ten migrations beginning with `20261201130001` add the catalog, assignments, versions, and application snapshot fields. They seed the supplied position terms and preserve the current legacy categories and leave policies as the historical baseline.

Where database grants are table- or column-specific, grant the web identity reads on the new tables, inserts for catalog revisions, assignments and effective policies, and the employee request snapshot fields. The legacy category history also needs update access to save account category changes made on the same day. Continue using the existing HR organization permission and separate annual allowance payment permission. There is no new worker or payroll integration.

## Settled allowance corrections

The original paid amount, date, reference, and officer stay on the annual allowance register. A user with the existing allowance payment permission can append a corrected amount with an effective date and reason. The application shows both values and the correction history. Corrections do not make another payment eligible. The position and leave policy page also links to the audited public holiday calendar. January 1 through December 31 remains the basis for annual entitlement and the once-per-year payment safeguard.

Apply `20261202110001_create_annual_allowance_corrections.sql` before activating this update. Where runtime grants are table-specific, the web identity needs SELECT and INSERT on the correction table.

## HR classification verification

Open Position and Leave Policy Management and use Employee classification review
to filter by department, employee name or ID, missing title or position,
verification status, conflicting position terms, or historical allowances.
From the employee profile, record the effective date and evidence. Managed terms
come from the position assignment and version effective on that date. A grade-only
verification requires HR to enter approved annual days and the exact allowance,
including zero when applicable. A new managed assignment records verification automatically in the same transaction.
An active catalogue revision applies to verified appointments from its effective date.
Prior requests and payment snapshots keep their original terms. Inactive terms cannot be verified for new entitlement calculations.

Pending HR Classification means an annual balance is unavailable. The staff member
can still view previously taken and reserved days and request casual leave under
the existing policy. The worker waits for verified terms on January 1, or on the
employee's account start date for a midyear hire. A later verification does not
establish earlier terms. When enabled, proration does not accrue annual days for
earlier unverified intervals.

For an existing finalized opening, verify the applicable historical terms and
record an opening reconciliation in the employee profile. The reconciliation
records both amounts, the verifier's evidence, and the reviewer's reason. It does
not edit the original opening amount or add a leave transaction.

Historical allowance holds are resolved using evidence effective on the request
start date. Verify the employee's terms for that date and use the audited allowance
adjustment to establish any missing payable amount. Outstanding amounts must match
verified terms. Corrections to paid allowances use the existing separate history;
the original payment and reference remain visible.

Before cutover, HR should confirm the evidence standard for grade-only
verification and historical changes, and check the employee accounts whose grade
was filled by the legacy migration. These migrations create no verification
records. Apply them to a representative staging copy and run
`php tests/employee-classification.php` against a migrated and seeded disposable
`dtrms_test_*` schema with loopback MySQL.

Run `php tests/employee-classification-upgrade.php` against a separate empty
disposable loopback schema to verify the two-migration upgrade preserves existing
records. For table-specific database grants, the application needs SELECT and
INSERT on both new tables. The scheduled worker uses the same updated
classification lookup and needs read access to the verification table.
