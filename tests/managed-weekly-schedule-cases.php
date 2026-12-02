<?php
declare(strict_types=1);

$managePath = '/supervisor/weekly-schedules';
$weekKey = $futureWeek->format('o-\WW');
$target = '?staff=' . $coverageStaff . '&week=' . $weekKey;
$self = '/staff/schedule?week=' . $weekKey;
$daysFor = static fn (DateTimeImmutable $week, array $offsets): array =>
    array_map(static fn (int $offset): string => $week->modify("+$offset days")->format('Y-m-d'),$offsets);
$originalDays = $daysFor($futureWeek,[0,2,4]);
$primaryDays = $daysFor($futureWeek,[0,3,4]);
$backupDays = $daysFor($futureWeek,[0,3,5]);

$coverageStaffBrowser->request($self,303,['csrf'=>$coverageStaffBrowser->request($self,200)->csrf(),
    'action'=>'submit','days'=>$originalDays]);
expect($authorizedReviewer->request($managePath . '?q=DUAL-STAFF',200)->contains('Dual Review Staff'),
    'department primary searches staff by ID');
$primarySchedule = $authorizedReviewer->request($managePath . $target,200);
expect($primarySchedule->contains(implode(', ',$originalDays)) && $primarySchedule->contains('Dual supervisor fixture'),
    'primary views selected dates and department');
$primaryScheduleToken = $primarySchedule->csrf();
$manageForm = ['csrf'=>$primaryScheduleToken,'action'=>'correct','days'=>$primaryDays,'reason'=>'Coverage change by primary'];
$authorizedReviewer->request($managePath . $target,422,array_replace($manageForm,['reason'=>' ']));
$authorizedReviewer->request($managePath . $target,422,array_replace($manageForm,['days'=>[$primaryDays[0],$primaryDays[0],$primaryDays[1]]]));
$anotherReviewer->request($managePath . $target,404);
$anotherReviewer->request($managePath . $target,404,array_replace($manageForm,[
    'csrf'=>$anotherReviewer->request($managePath,200)->csrf(),
]));
$coverageStaffBrowser->request($managePath . $target,403,$manageForm);
$authorizedReviewer->request($managePath . $target,303,$manageForm);
expect($coverageStaffBrowser->request('/staff',200)->contains(implode(', ',$primaryDays))
    && $coverageStaffBrowser->request($self,200)->contains('Coverage change by primary'), 'staff sees schedule immediately on dashboard and history');
$staffNotice = $coverageStaffBrowser->request('/notifications',200);
expect($staffNotice->contains(implode(', ',$primaryDays)) && $staffNotice->contains($self)
    && $staffNotice->contains('Next supervisor'), 'linked notification names the supervisor and lists the actual dates');

$hr->request($coveragePage,303,['csrf'=>$coverageHrCsrf,'supervisor_id'=>$otherReviewerId,'assignment_role'=>'backup']);
$backupScheduleToken = $anotherReviewer->request($managePath . $target,200)->csrf();
$anotherReviewer->request($managePath . $target,303,array_replace($manageForm,[
    'csrf'=>$backupScheduleToken,'days'=>$backupDays,'reason'=>'Coverage change by backup',
]));
expect($coverageStaffBrowser->request($self,200)->contains('Coverage change by backup')
    && $coverageStaffBrowser->contains(implode(', ',$backupDays)), 'backup can change the same authorized schedule');
$dayRow = $flexMonitor->dashboard(['staff'=>$coverageStaff],$futureWeek,$futureWeek->modify('+6 days'),$todayFlex)['rows'][0];
expect((int) $dayRow['expected'] === 3 && $dayRow['selected_dates'] === implode(', ',$backupDays), 'monitoring recalculates the new dates');

$officerRoute = '/hr-officer/weekly-schedules';
expect(!$officerBrowser->request('/hr-officer', 200)->contains('Departmental Staff Duty Schedule'),
    'HR Officer without schedule permission cannot see the duty overview');
$officerBrowser->request($officerRoute . $target,403);
$officerBrowser->request($officerRoute . $target,403,$manageForm);
$permission = $db->prepare("INSERT INTO role_permissions(role_id,permission_id)
    SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='hr_officer' AND p.code='manage_staff_weekly_schedules'");
$permission->execute();
$officerTarget = '?staff=' . $journeyId . '&week=' . $weekKey;
$officerToken = $officerBrowser->request($officerRoute . $officerTarget,200)->csrf();
$officerBrowser->request($officerRoute . $officerTarget,303,['csrf'=>$officerToken,'action'=>'correct',
    'days'=>$originalDays,'reason'=>'HR officer changes another staff schedule']);
expect($journey->request($self,200)->contains('HR officer changes another staff schedule'), 'granted HR officer can correct another staff member');

$lockedWeek = \Dtrms\Services\WeeklyCompliance::week(new DateTimeImmutable($coverageRecord['report_date']));
$lockedKey = $lockedWeek->format('o-\WW');
$lockedTarget = '?staff=' . $coverageStaff . '&week=' . $lockedKey;
$db->prepare('UPDATE users SET created_at=? WHERE id=?')->execute([$lockedWeek->modify('-7 days')->format('Y-m-d H:i:s'),$coverageStaff]);
$db->prepare("UPDATE system_settings SET setting_value=LEAST(setting_value,?) WHERE setting_key='flexible_schedule_start'")
    ->execute([$lockedWeek->format('Y-m-d')]);
$reportOffset = (int) (new DateTimeImmutable($coverageRecord['report_date']))->format('N') - 1;
$possible = array_values(array_diff(range(0,6),[$reportOffset]));
$includingReport = $daysFor($lockedWeek,[$reportOffset,$possible[0],$possible[1]]);
$withoutReport = $daysFor($lockedWeek,array_slice($possible,0,3));
$recordedAt = \Dtrms\Services\WeeklyCompliance::utc((new DateTimeImmutable($coverageRecord['report_date']))->setTime(16,0));
$db->prepare('UPDATE daily_reports SET first_submitted_at=? WHERE id=?')->execute([$recordedAt,$coverageId]);
$lockedCompliance = static fn (): array => $flexMonitor->dashboard(
    ['staff'=>$coverageStaff],$lockedWeek,$lockedWeek->modify('+6 days'),new DateTimeImmutable())['rows'][0];
$primaryForm = ['csrf'=>$primaryScheduleToken,'action'=>'correct','days'=>$includingReport,'reason'=>'Reconstruct the confirmed schedule'];
$authorizedReviewer->request($managePath . $lockedTarget,303,$primaryForm);
$beforeLocked = $lockedCompliance();
expect((int) $beforeLocked['submitted'] >= 1, 'scheduled report earns compliance credit before the correction');
$authorizedReviewer->request($managePath . $lockedTarget,422,array_replace($primaryForm,['days'=>$withoutReport,'reason'=>'']));
$noticeCount = (int) $db->query("SELECT COUNT(*) FROM notification_events WHERE type='weekly_schedule_updated'")->fetchColumn();
$db->exec("CREATE TRIGGER fail_schedule_notice BEFORE INSERT ON notifications FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Test queue failure'");
try {
    $authorizedReviewer->request($managePath . $lockedTarget,500,array_replace($primaryForm,['days'=>$withoutReport,'reason'=>'Roll back failed notice']));
} finally {
    $db->exec('DROP TRIGGER fail_schedule_notice');
}
expect((int) $db->query("SELECT COUNT(*) FROM notification_events WHERE type='weekly_schedule_updated'")->fetchColumn() === $noticeCount
    && in_array($coverageRecord['report_date'],$flexSchedules->get($coverageStaff,$lockedWeek->format('Y-m-d'))['days'],true),
    'failed notification rolls back both the schedule and queued event');
$authorizedReviewer->request($managePath . $lockedTarget,303,array_replace($primaryForm,[
    'days'=>$withoutReport,'reason'=>'Replace a day in the locked week',
]));
$hrManagement = $hr->request('/hr-manager/weekly-schedules' . $lockedTarget,200);
expect($hrManagement->contains('HR review required') && $hrManagement->contains('Replace a day in the locked week')
    && $hrManagement->contains('Previous dates'), 'HR sees held report review flag and preserved change history');
expect((int) $db->query("SELECT COUNT(*) FROM daily_reports WHERE id=$coverageId")->fetchColumn() === 1
    && (int) $db->query("SELECT COUNT(*) FROM report_approvals WHERE report_id=$coverageId")->fetchColumn() === 1,
    'report and supervisor decision survive removal of the report date from the schedule');
$flag = $db->query("SELECT COUNT(*) FROM notification_events WHERE type='weekly_schedule_report_review' AND user_id=$managerId")->fetchColumn();
expect((int) $flag > 0, 'HR is notified about the preserved report');
$afterLocked = $lockedCompliance();
expect((int) $beforeLocked['submitted'] - (int) $afterLocked['submitted'] === 1
    && $beforeLocked['actual'] === $afterLocked['actual'], 'removed dates lose matching credit while preserving submitted report totals');
$confirmedAfter = $flexSchedules->get($coverageStaff,$lockedWeek->format('Y-m-d'));
$historyRow = $flexSchedules->history($coverageStaff,(int) $confirmedAfter['id'])[0];
$historyMeta = json_decode($historyRow['metadata'],true,32,JSON_THROW_ON_ERROR);
expect($historyMeta['actor_role'] === 'supervisor' && $historyMeta['source'] === 'supervisor'
    && $historyMeta['reason'] === 'Replace a day in the locked week', 'audit history preserves actor role, source and explanation');
expect($confirmedAfter['status'] === 'locked' && $confirmedAfter['days'] === $withoutReport, 'corrected historical schedule stays locked');
$exemptionPath = '/hr-manager/weekly-schedules?' . http_build_query([
    'staff'=>$journeyId,'week'=>$overlapWeek->format('o-\WW'),
]);
$hr->request($exemptionPath,303,['csrf'=>$hr->request($exemptionPath,200)->csrf(),'action'=>'correct',
    'days'=>$daysFor($overlapWeek,[0,2,5]),'reason'=>'Move an exempted date to a new day']);
$afterExemptions = $flexMonitor->dashboard(['staff'=>$journeyId],$overlapWeek,$overlapWeek->modify('+6 days'),$todayFlex)['rows'][0];
expect((int) $afterExemptions['expected'] === 1 && (int) $afterExemptions['outstanding'] === 1
    && (int) $afterExemptions['absence_days'] === 1 && (int) $afterExemptions['exempt_days'] === 1,
    'schedule changes count new days and continue to apply leave and absence once each');
echo "PASS: managed schedules, department scope, role grants, history, compliance, notifications and atomic rollback\n";
