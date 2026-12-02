<?php
declare(strict_types=1);

$auditWeek = $futureWeek->modify('+7 days');
$auditDays = $daysFor($auditWeek,[0,2,4]);
$auditSchedule = '/supervisor/weekly-schedules?' . http_build_query(['staff'=>$coverageStaff,'week'=>$auditWeek->format('o-\WW')]);
$backupSchedule = $anotherReviewer->request($auditSchedule,200);
$anotherReviewer->request($auditSchedule,303,[
    'csrf'=>$backupSchedule->csrf(),'action'=>'correct','days'=>$auditDays,'reason'=>'Integration audit schedule',
]);
$absenceForm = $anotherReviewer->request('/absences',200);
expect($absenceForm->contains('Dual Review Staff'), 'department-only backup can select the staff member in the absence workflow');
$anotherReviewer->request('/absences',303,[
    'csrf'=>$absenceForm->csrf(),'staff'=>$coverageStaff,'date'=>$auditDays[0],
    'action'=>'save','reason'=>'Integration absence','note'=>'Department coverage only',
]);
$auditAbsence = (int) $db->query('SELECT MAX(id) FROM staff_absence_requests')->fetchColumn();
$auditAbsencePath = '/absences?id=' . $auditAbsence;
$hr->request($auditAbsencePath,303,['csrf'=>$hr->request($auditAbsencePath,200)->csrf(),'action'=>'approve']);
$auditCompliance = static fn (): array => $flexMonitor->dashboard(
    ['staff'=>$coverageStaff],$auditWeek,$auditWeek->modify('+6 days'),new DateTimeImmutable())['rows'][0];
expect((int) $auditCompliance()['expected'] === 2 && (int) $auditCompliance()['absence_days'] === 1,
    'department-only backup absence notification produces one HR-approved exemption');
$db->prepare('UPDATE users SET future_reports_through=? WHERE id=?')->execute([$auditDays[0],$coverageStaff]);
$auditEntryForm = $coverageStaffBrowser->request($editor,200);
expect(preg_match('/name="entry_key" value="([a-f0-9]{32})"/',$auditEntryForm->body(),$auditEntry) === 1,'integration report has an entry token');
$coverageStaffBrowser->request($editor,303,array_replace($complete,[
    'csrf'=>$auditEntryForm->csrf(),'entry_key'=>$auditEntry[1],'report_date'=>$auditDays[0],
]));
$auditReportQuery = $db->prepare('SELECT id,lock_version,entry_opened_at FROM daily_reports WHERE staff_id=? AND report_date=?');
$auditReportQuery->execute([$coverageStaff,$auditDays[0]]);
$auditReport = $auditReportQuery->fetch();
$auditReportId = (int) $auditReport['id'];
$assignedTask = '/supervisor/report?id=' . $auditReportId . chr(34) . '>Review report';
expect(substr_count($anotherReviewer->request('/supervisor',200)->body(),$assignedTask)===1,
    'Authorized backup sees the report as one pending action');
expect(substr_count($authorizedReviewer->request('/supervisor',200)->body(),$assignedTask)===1,
    'Primary supervisor sees the same report once');

expect((int) $auditCompliance()['expected'] === 3 && (int) $auditCompliance()['submitted'] === 1
    && (int) $auditCompliance()['absence_days'] === 0, 'report and exemption never both receive credit for the same date');
expect(concurrentReview($db,$coverageStaff,$replacement,$auditReport,'supervisor',$otherReviewerId) === ['409','approved'],
    'primary and backup competing for the same revision produce exactly one decision');
$auditApproval = $db->query("SELECT reviewer_id,stage FROM report_approvals WHERE report_id=$auditReportId")->fetchAll();
expect(count($auditApproval) === 1 && $auditApproval[0]['stage'] === 'supervisor'
    && in_array((int) $auditApproval[0]['reviewer_id'],[$replacement,$otherReviewerId],true), 'race retains actual supervisor identity only');
$auditHrPath = '/hr/reports/view?id=' . $auditReportId;
expect($hr->request('/hr-manager',200)->contains($auditHrPath . '"'),'Same-revision supervisor approval puts the report in HR actions');
expect(!$anotherReviewer->request('/supervisor',200)->contains($assignedTask),'Supervisor dashboard drops the approved report');
$hr->request($auditHrPath,303,['csrf'=>$hr->request($auditHrPath,200)->csrf(),'decision'=>'approved','lock_version'=>'2']);
$finalAudit = $db->query("SELECT status,entry_opened_at FROM daily_reports WHERE id=$auditReportId")->fetch();
expect($finalAudit['status'] === 'hr_approved' && $finalAudit['entry_opened_at'] === $auditReport['entry_opened_at']
    && (int) $db->query("SELECT COUNT(*) FROM report_approvals WHERE report_id=$auditReportId")->fetchColumn() === 2,
    'separate HR approval preserves opening timestamp and both decision records');
$db->prepare('UPDATE users SET future_reports_through=? WHERE id=?')->execute([$auditDays[1],$coverageStaff]);
$racingForm = $coverageStaffBrowser->request($editor,200);
expect(preg_match('/name="entry_key" value="([a-f0-9]{32})"/',$racingForm->body(),$racingEntry) === 1,'conflicting review fixture gets its own entry token');
$coverageStaffBrowser->request($editor,303,array_replace($complete,[
    'csrf'=>$racingForm->csrf(),'entry_key'=>$racingEntry[1],'report_date'=>$auditDays[1],
]));
$auditReportQuery->execute([$coverageStaff,$auditDays[1]]);
$conflictingReport = $auditReportQuery->fetch();
$conflictingId = (int) $conflictingReport['id'];
$conflictingOutcomes = concurrentReview($db,$coverageStaff,$replacement,$conflictingReport,'supervisor',$otherReviewerId,'returned');
expect($conflictingOutcomes[0] === '409' && in_array($conflictingOutcomes[1],['approved','returned'],true),
    'simultaneous approval and return from different supervisors produce exactly one successful decision');
$conflictingDecision = $db->query("SELECT a.decision,a.reviewer_id,r.status FROM daily_reports r
    JOIN report_approvals a ON a.report_id=r.id WHERE r.id=$conflictingId")->fetchAll();
$primaryWon = $conflictingOutcomes[1] === 'approved';
expect(count($conflictingDecision) === 1 && (int) $conflictingDecision[0]['reviewer_id'] === ($primaryWon ? $replacement : $otherReviewerId)
    && $conflictingDecision[0]['status'] === ($primaryWon ? 'pending_hr' : 'returned_by_supervisor'),
    'stored decision and workflow status agree with the winning reviewer');

echo "PASS: cross-module backup schedule, absence, same-date report, distinct-supervisor race and final HR approval\n";

if ($smtpPort !== false && $smtpPort !== '') {
    $oldMailPolicy = $storedSettings->configuration();
    $scheduleMailPolicy = array_replace($oldMailPolicy,[
        'email_enabled'=>true,'smtp_host'=>'127.0.0.1','smtp_port'=>(int) $smtpPort,'smtp_encryption'=>'tls',
        'email_from'=>'notifications@example.test',
    ]);
    $storedSettings->update($adminId,$scheduleMailPolicy,$storedSettings::version($oldMailPolicy));
    $mailSchedule = '/supervisor/weekly-schedules?' . http_build_query([
        'staff'=>$coverageStaff,'week'=>$auditWeek->format('o-\WW'),
    ]);
    $mailDays = $daysFor($auditWeek,[0,3,5]);
    $anotherReviewer->request($mailSchedule,303,[
        'csrf'=>$anotherReviewer->request($mailSchedule,200)->csrf(),'action'=>'correct',
        'days'=>$mailDays,'reason'=>'Verify real schedule email',
    ]);
    $smtpDelivery = new \Dtrms\Services\SmtpDelivery($scheduleMailPolicy,[
        'base_url'=>'https://dtrms.example.test','username'=>'','password'=>'','relay_host'=>'',
        'ca_file'=>getenv('DTRMS_TEST_SMTP_CA_FILE') ?: '',
    ]);
    $mailResult = (new \Dtrms\Models\EmailQueue($db))->drain([$smtpDelivery,'send'],100);
    expect($mailResult['sent'] >= 1,'schedule email delivered by PHPMailer TLS relay');
    $journalLines = array_map(static fn (string $line): array => json_decode($line,true,32,JSON_THROW_ON_ERROR),
        file(getenv('DTRMS_TEST_SMTP_JOURNAL'),FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    $scheduleMessages = array_values(array_filter($journalLines,static fn (array $entry): bool =>
        $entry['recipient'] === 'dual-review@example.test' && str_contains($entry['message'],'Weekly work schedule updated')));
    expect(count($scheduleMessages) === 1
        && str_contains($scheduleMessages[0]['message'],'Open weekly schedule')
        && str_contains($scheduleMessages[0]['message'],$auditWeek->format('o-\WW'))
        && str_contains($scheduleMessages[0]['message'],$mailDays[1]), 'real schedule email contains actual dates and the linked week');
    $storedSettings->update($adminId,$oldMailPolicy,$storedSettings::version($scheduleMailPolicy));
    echo "PASS: PHPMailer delivered the real schedule change and exact week link over TLS\n";
}
