<?php
declare(strict_types=1);

// Loaded by authentication.php against a disposable database.
$dutyWeekKey = $auditWeek->format('o-\WW');
$dutyWeekQuery = '?duty_week=' . $dutyWeekKey;
$fixture->execute([$coverageDept, 'DUTY-DRAFT', 'Duty Overview Draft Staff', 'duty-draft@example.test', $hash]);
$dutyDraft = (int) $db->lastInsertId();
$fixture->execute([$deptId, 'DUTY-PRIVATE', 'Duty Overview Unassigned Staff', 'duty-private@example.test', $hash]);
$dutyPrivate = (int) $db->lastInsertId();
$flexSchedules->change($dutyDraft, $dutyDraft, $auditWeek, $auditDays, 'draft', '', false, new DateTimeImmutable());

$editDutyStaff = '/hr-manager/staff/edit?id=' . $coverageStaff;
$dutyEdit = ['csrf' => $hr->request($editDutyStaff, 200)->csrf(), 'staff_id' => 'DUAL-STAFF',
    'name' => 'Dual Review Staff', 'email' => 'dual-review@example.test', 'department_id' => $coverageDept];
$hr->request($editDutyStaff, 422, $dutyEdit + ['job_title' => ['invalid']]);
$hr->request($editDutyStaff, 303, $dutyEdit + ['job_title' => 'Programme Officer']);
$hr->request($editDutyStaff, 303, $dutyEdit);
expect($hr->request($editDutyStaff, 200)->contains('Programme Officer'), 'HR can set a position and older submissions preserve it');

$leaveDate = $auditDays[1];
$pendingDate = $auditDays[2];
$addDutyLeave = $db->prepare("INSERT INTO staff_leaves (user_id,leave_type,start_date,end_date,reason,status,approved_by,approved_at,created_by)
    VALUES (?,'annual',?,?,'Private duty test reason',?, ?, IF(? IS NULL,NULL,CURRENT_TIMESTAMP),?)");
$addDutyLeave->execute([$coverageStaff, $leaveDate, $leaveDate, 'approved', $managerId, $managerId, $managerId]);
$addDutyLeave->execute([$coverageStaff, $pendingDate, $pendingDate, 'pending', null, null, $managerId]);

$card = static fn (int $id): string => 'data-duty-staff="' . $id . '"';
$state = static fn (string $date, string $status): string => 'data-duty-day="' . $date . '" data-duty-state="' . $status . '"';
foreach ([$authorizedReviewer, $anotherReviewer] as $reviewer) {
    $overview = $reviewer->request('/supervisor' . $dutyWeekQuery, 200);
    expect($overview->contains('Departmental Weekly Schedule') && $overview->contains($card($coverageStaff))
        && $overview->contains($card($dutyDraft)) && !$overview->contains('Duty Overview Unassigned Staff'),
        'primary and backup dashboards show all scoped staff automatically');
    $individual = '/supervisor/weekly-schedules?' . http_build_query(['staff' => $coverageStaff, 'week' => $dutyWeekKey]);
    expect($overview->contains(e($individual)), 'overview links to the existing individual schedule');
    expect($reviewer->request($individual, 200)->contains('Integration audit schedule'), 'individual schedule history remains available');
    $personDuty = $reviewer->request('/supervisor' . $dutyWeekQuery . '&duty_staff=' . $coverageStaff, 200);
    expect($personDuty->contains('Programme Officer') && $personDuty->contains($state($leaveDate, 'leave'))
        && $personDuty->contains($state($auditDays[0], 'absence')) && !$personDuty->contains('Private duty test reason'),
        'scoped card shows saved position and approved exemption states without private reasons');
    expect(!$reviewer->request('/supervisor' . $dutyWeekQuery . '&duty_staff=' . $dutyPrivate, 200)->contains($card($dutyPrivate)),
        'forged staff filter cannot show unauthorized schedule data');
}

$hrDuty = '/hr-manager' . $dutyWeekQuery . '&duty_department=' . $coverageDept;
$hrOverview = $hr->request($hrDuty, 200);
expect($hrOverview->contains('Departmental Staff Duty Schedule') && $hrOverview->contains($card($coverageStaff))
    && $hrOverview->contains($card($dutyDraft)) && !$hrOverview->contains($card($dutyPrivate)), 'HR filters schedule cards by department');
$missing = $hr->request($hrDuty . '&duty_status=missing', 200);
expect($missing->contains($card($dutyDraft) . ' data-duty-status="missing"') && !$missing->contains($card($coverageStaff))
    && $missing->contains('Schedule missing'), 'draft schedules appear in the missing filter');
$absenceOnly = $hr->request($hrDuty . '&duty_filter=absence', 200);
expect($absenceOnly->contains($card($coverageStaff)) && !$absenceOnly->contains($card($dutyDraft)), 'absence filter uses approved exemptions in the period');
$singleDay = $hr->request($hrDuty . '&duty_date=' . $leaveDate . '&duty_mode=date', 200);
expect($singleDay->contains($state($leaveDate, 'leave')) && !$singleDay->contains('data-duty-day="' . $auditDays[0] . '"'),
    'single date view displays only the selected day');
$pendingOnly = $hr->request($hrDuty . '&duty_date=' . $pendingDate . '&duty_mode=date', 200);
expect(!$pendingOnly->contains($state($pendingDate, 'leave')), 'pending leave does not change the day state');
expect($officerBrowser->request('/hr-officer' . $dutyWeekQuery, 200)->contains('Departmental Staff Duty Schedule'), 'HR Officer with schedule permission sees the overview');
$coverageStaffBrowser->request('/supervisor' . $dutyWeekQuery, 403);
$hr->request('/hr-manager?duty_week=2026-W99', 422);
$hr->request('/hr-manager?duty_date[]=bad', 422);
$nowDuty = new DateTimeImmutable();
$todayDuty = $nowDuty->format('Y-m-d');
$currentDutyWeek = \Dtrms\Services\WeeklyCompliance::week($nowDuty);
$currentDutyKey = $currentDutyWeek->format('o-\WW');
$db->prepare("UPDATE system_settings SET setting_value=LEAST(setting_value,?) WHERE setting_key='flexible_schedule_start'")
    ->execute([$currentDutyWeek->format('Y-m-d')]);
$dutyDates = array_unique([$todayDuty, ...$daysFor($currentDutyWeek, [0, 2, 4])]);
sort($dutyDates);
$dutyDates = array_slice(array_values(array_diff($dutyDates, [$todayDuty])), 0, 2);
$dutyDates[] = $todayDuty;
$flexSchedules->change($dutyDraft, $managerId, $currentDutyWeek, $dutyDates, 'correct',
    'Duty overview current-day fixture', true, $nowDuty, 'hr_manager');
$todayQuery = '/supervisor?duty_week=' . $currentDutyKey . '&duty_staff=' . $dutyDraft;
expect($authorizedReviewer->request($todayQuery . '&duty_filter=today', 200)->contains($state($todayDuty, 'scheduled')),
    'scheduled-today filter uses the live confirmed dates');
$addDutyLeave->execute([$dutyDraft, $todayDuty, $todayDuty, 'approved', $managerId, $managerId, $managerId]);
expect(!$authorizedReviewer->request($todayQuery . '&duty_filter=today', 200)->contains($card($dutyDraft))
    && $authorizedReviewer->request($todayQuery . '&duty_filter=leave', 200)->contains($state($todayDuty, 'leave')),
    'approved leave takes effect immediately in the duty and leave filters');

if ($dutyBrowserPassword = getenv('DTRMS_BROWSER_PASSWORD')) {
    $db->prepare("UPDATE users SET is_active=TRUE,must_change_password=FALSE,password_hash=? WHERE email IN
        ('staff@example.test','supervisor@example.test','hr_officer@example.test','hr_manager@example.test','admin@example.test')")
        ->execute([\Dtrms\Services\PasswordPolicy::hash($dutyBrowserPassword)]);
    $db->prepare("INSERT INTO supervisor_assignments(staff_id,supervisor_id,assigned_by,change_reason)
        SELECT ?,u.id,?,'Browser overview fixture' FROM users u WHERE u.email='supervisor@example.test'")
        ->execute([$dutyPrivate, $managerId]);
}

echo "PASS: duty overview scope, primary and backup coverage, department and date filters, drafts, leave, absence, position and existing schedule history\n";
