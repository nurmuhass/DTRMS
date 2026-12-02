<?php
declare(strict_types=1);

$absencePath = '/absences';
$absenceSupervisorToken = $anotherReviewer->request($absencePath, 200)->csrf();
$absenceHrToken = $hr->request($absencePath, 200)->csrf();
$absenceRequest = [
    'csrf'=>$absenceSupervisorToken,'action'=>'save','staff'=>$journeyId,
    'date'=>$edgeDates[0],'reason'=>'Official appointment','note'=>'Supervisor confirmed the appointment.',
];
$absenceWeekRow = static fn (): array => $flexMonitor->dashboard(
    ['staff'=>$journeyId],$edgeWeek,$edgeWeek->modify('+6 days'),$todayFlex)['rows'][0];
$authorizedReviewer->request($absencePath, 404, array_replace($absenceRequest, [
    'csrf'=>$authorizedReviewer->request($absencePath, 200)->csrf(),
]));
$anotherReviewer->request($absencePath, 422, array_replace($absenceRequest, ['date'=>$edgeWeek->modify('+1 day')->format('Y-m-d')]));
$anotherReviewer->request($absencePath, 303, $absenceRequest);
$absenceId = (int) $db->query('SELECT MAX(id) FROM staff_absence_requests')->fetchColumn();
$absenceDetail = "$absencePath?id=$absenceId";
$anotherReviewer->request($absencePath, 409, $absenceRequest);
expect((int) $absenceWeekRow()['expected'] === 3, 'pending absence does not reduce expected submissions');
expect($hr->request($absencePath, 200)->contains('Pending HR review')
    && $hr->request($absenceDetail, 200)->contains('Supervisor confirmed the appointment.'), 'HR can review pending absence and notes');
expect($hr->request('/notifications', 200)->contains('/absences?id=' . $absenceId), 'supervisor submission links HR to the absence');
$journey->request($absenceDetail, 404);
$journey->request($absenceDetail, 403, ['csrf'=>$journeyToken,'action'=>'approve']);
$adminBrowser->request($absenceDetail, 403);
$anotherReviewer->request($absenceDetail, 403, ['csrf'=>$absenceSupervisorToken,'action'=>'approve']);
$hr->request($absenceDetail, 303, ['csrf'=>$absenceHrToken,'action'=>'approve','comment'=>'Authorized absence']);
$hr->request($absenceDetail, 409, ['csrf'=>$absenceHrToken,'action'=>'approve']);
$approvedAbsence = $absenceWeekRow();
expect((int) $approvedAbsence['expected'] === 2 && (int) $approvedAbsence['submitted'] === 0
    && $approvedAbsence['absence_dates'] === $edgeDates[0], 'approval exempts exactly one date without adding a report');
$monitoringQuery = http_build_query(['week'=>$edgeWeek->format('o-\WW'),'staff'=>$journeyId]);
expect($hr->request('/hr-manager/submissions?' . $monitoringQuery,200)->contains('Approved absence exemptions')
    && $hr->contains($edgeDates[0]), 'HR monitoring displays the approved exemption date');
expect($journey->request($absenceDetail, 200)->contains('Authorized absence')
    && $journey->request('/notifications', 200)->contains($absenceDetail), 'staff can view the decision and linked notification');
expect($anotherReviewer->request('/notifications', 200)->contains($absenceDetail), 'submitting supervisor receives a linked decision');

$anotherReviewer->request($absencePath, 303, array_replace($absenceRequest, ['date'=>$edgeDates[1]]));
$rejectedId = (int) $db->query('SELECT MAX(id) FROM staff_absence_requests')->fetchColumn();
$hr->request("$absencePath?id=$rejectedId", 303, ['csrf'=>$absenceHrToken,'action'=>'reject','comment'=>'Attendance remains expected.']);
expect((int) $absenceWeekRow()['expected'] === 2, 'rejection preserves expected submissions');
$db->prepare('UPDATE users SET future_reports_through=? WHERE id=?')->execute([$edgeDates[0],$journeyId]);
$journeyReport($edgeDates[0]);
$afterConflict = $absenceWeekRow();
expect((int) $afterConflict['expected'] === 3 && (int) $afterConflict['submitted'] === 1
    && (int) $afterConflict['absence_days'] === 0 && (int) $afterConflict['outstanding'] === 2,
    'later report counts once and displaces same-date exemption');
expect($hr->request($absenceDetail, 200)->contains('Report conflict requires HR review.'), 'conflict is visible to HR');
$hr->request($absenceDetail, 303, ['csrf'=>$absenceHrToken,'action'=>'acknowledge','comment'=>'Count the submitted report.']);
expect($hr->request($absenceDetail, 200)->contains('Report conflict reviewed.'), 'HR can review and close the conflict flag');
$hr->request($absenceDetail, 303, ['csrf'=>$absenceHrToken,'action'=>'cancel','comment'=>'Close the superseded exemption.']);
expect($hr->request($absenceDetail, 200)->contains('Authorized absence'), 'approval comments survive cancellation in history');

$anotherReviewer->request($absencePath, 303, array_replace($absenceRequest, ['date'=>$edgeDates[2]]));
$cancelId = (int) $db->query('SELECT MAX(id) FROM staff_absence_requests')->fetchColumn();
$cancelDetail = "$absencePath?id=$cancelId";
$anotherReviewer->request($cancelDetail, 303, array_replace($absenceRequest, [
    'date'=>$edgeDates[2], 'reason'=>'Updated reason for the appointment',
]));
expect($hr->request($cancelDetail, 200)->contains('Updated reason for the appointment')
    && $hr->contains('Previous request'), 'pending edits preserve the original reason in history');
expect(concurrentReview($db,$journeyId,$managerId,['id'=>$cancelId,'lock_version'=>0],'absence') === ['409','approved'],
    'concurrent HR approvals produce exactly one decision');
expect((int) $absenceWeekRow()['expected'] === 2, 'an exemption applies to the other selected date');
$hr->request($cancelDetail, 303, ['csrf'=>$absenceHrToken,'action'=>'cancel','comment'=>'Attendance restored']);
expect((int) $absenceWeekRow()['expected'] === 3, 'cancellation restores the expected report');
$impactAudit = $db->prepare("SELECT metadata FROM audit_logs WHERE event='absence_approved' AND object_type='staff_absence' AND object_id=?");
$impactAudit->execute([$cancelId]);
$impact = json_decode($impactAudit->fetchColumn(), true, 32, JSON_THROW_ON_ERROR);
expect((int) $impact['compliance_before']['expected'] === 3
    && (int) $impact['compliance_after']['expected'] === 2, 'approval audit stores the compliance adjustment');

$overlapWeek = $edgeWeek->modify('+7 days');
$overlapDates = array_map(static fn (int $day): string => $overlapWeek->modify("+$day days")->format('Y-m-d'), [0,2,4]);
$flexSchedules->change($journeyId,$journeyId,$overlapWeek,$overlapDates,'submit','',false,$todayFlex);
$hr->request($leaveBase . '/edit',303,[
    'csrf'=>$leaveCsrf,'user_id'=>$journeyId,'leave_type'=>'annual','start_date'=>$overlapDates[0],
    'end_date'=>$overlapDates[0],'reason'=>'Overlap fixture',
]);
$decideLeave($lastLeave(),'0','approve',303);
foreach ($overlapDates as $date) {
    $anotherReviewer->request($absencePath,303,array_replace($absenceRequest,['date'=>$date]));
    $id = (int) $db->query('SELECT MAX(id) FROM staff_absence_requests')->fetchColumn();
    $hr->request("$absencePath?id=$id",303,['csrf'=>$absenceHrToken,'action'=>'approve']);
}
$overlapResult = $flexMonitor->dashboard(['staff'=>$journeyId],$overlapWeek,$overlapWeek->modify('+6 days'),$todayFlex)['rows'][0];
expect((int) $overlapResult['expected'] === 0 && $overlapResult['percentage'] === null
    && (int) $overlapResult['absence_days'] === 2 && (int) $overlapResult['exempt_days'] === 1,
    'overlapping leave reduces a date once, and zero expected submissions has no percentage');
echo "PASS: absence permissions, notifications, concurrent decisions, audit history, leave overlap and report precedence\n";
