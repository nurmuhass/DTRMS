<?php
declare(strict_types=1);

$coverageDepartment = $db->prepare("INSERT INTO departments(code,name) VALUES('DUAL-REVIEW','Dual supervisor fixture')");
$coverageDepartment->execute();
$coverageDept = (int) $db->lastInsertId();
$fixture->execute([$coverageDept,'DUAL-STAFF','Dual Review Staff','dual-review@example.test',\Dtrms\Services\PasswordPolicy::hash($newPassword)]);
$coverageStaff = (int) $db->lastInsertId();
$coverageStaffBrowser = new TestBrowser($argv[1]);
$loginWith($coverageStaffBrowser,'dual-review@example.test',$newPassword,303,'/');
$coveragePage = '/hr-manager/departments/supervision?id=' . $coverageDept;
$coverageHrCsrf = $hr->request($coveragePage,200)->csrf();
$coverageStaffBrowser->request($coveragePage,403);
$hr->request($coveragePage,303,['csrf'=>$coverageHrCsrf,'supervisor_id'=>$replacement,'assignment_role'=>'primary']);
$hr->request($coveragePage,303,['csrf'=>$coverageHrCsrf,'supervisor_id'=>$otherReviewerId,'assignment_role'=>'backup']);
expect($hr->request($coveragePage,200)->contains('Current and previous assignments'), 'HR sees department assignment history');

$coverageForm = $coverageStaffBrowser->request($editor,200);
$coverageToken = $coverageForm->csrf();
expect(preg_match('/name="entry_key" value="([a-f0-9]{32})"/',$coverageForm->body(),$coverageKey) === 1, 'entry token from server');
$coveragePost = array_replace($complete,['csrf'=>$coverageToken,'entry_key'=>$coverageKey[1],'report_date'=>$yesterday,
    'additional_information'=>'Optional staff context for reviewers','entry_opened_at'=>'2001-01-01 00:00:00']);
foreach (['content','achievement','challenges'] as $mandatory) {
    $coverageStaffBrowser->request($editor,422,array_replace($coveragePost,[$mandatory=>" \u{00a0}"]));
}
$coverageStaffBrowser->request($editor,303,$coveragePost);
$coverageRecord = $db->query("SELECT * FROM daily_reports WHERE staff_id=$coverageStaff")->fetch();
$coverageId = (int) $coverageRecord['id'];
$coverageReview = '/supervisor/report?id=' . $coverageId;
expect($coverageRecord['report_date'] === $yesterday && report_local_date($coverageRecord['entry_opened_at']) === (new DateTimeImmutable('today'))->format('Y-m-d')
    && (int)$coverageRecord['working_minutes'] > 0, 'department-only coverage permits submission and stores true backdated entry');
expect($authorizedReviewer->request($coverageReview,200)->contains('Optional staff context for reviewers')
    && $authorizedReviewer->contains('Backdated report'), 'primary can review and see additional information');
expect($anotherReviewer->request('/supervisor/reports?name=Dual+Review+Staff',200)->contains($coverageRecord['reference_number']), 'backup can see pending queue');
expect($anotherReviewer->request('/notifications',200)->contains($coverageReview), 'backup receives linked notice');
$backupToken = $anotherReviewer->request($coverageReview,200)->csrf();
$anotherReviewer->request($coverageReview,422,['csrf'=>$backupToken,'lock_version'=>'1','decision'=>'returned','note_to_hr'=>'Private note only']);
$anotherReviewer->request($coverageReview,303,['csrf'=>$backupToken,'lock_version'=>'1','decision'=>'approved','comments'=>'Shared decision',
    'note_to_hr'=>'Confidential backup note for HR']);
$primaryToken = $authorizedReviewer->request($coverageReview,200)->csrf();
$authorizedReviewer->request($coverageReview,409,['csrf'=>$primaryToken,'lock_version'=>'1','decision'=>'approved']);
expect(!$authorizedReviewer->contains('Confidential backup note for HR')
    && !$coverageStaffBrowser->request($show . '?id=' . $coverageId,200)->contains('Confidential backup note for HR'), 'supervisor and staff cannot read confidential HR note');
$coverageHrPath = '/hr/reports/view?id=' . $coverageId;
expect($hr->request($coverageHrPath,200)->contains('Confidential backup note for HR')
    && $hr->contains('Optional staff context for reviewers'), 'HR sees backup note and staff information while final approval is pending');
expect($db->query("SELECT status FROM daily_reports WHERE id=$coverageId")->fetchColumn() === 'pending_hr'
    && (int) $db->query("SELECT reviewer_id FROM report_approvals WHERE report_id=$coverageId AND stage='supervisor'")->fetchColumn() === $otherReviewerId,
    'actual backup reviewer is recorded and HR approval remains separate');
$correction = '/hr/reports/entry-time?id=' . $coverageId;
$correctionTime = (new DateTimeImmutable('-1 hour'))->format('Y-m-d\TH:i');
$coverageStaffBrowser->request($correction,403,['csrf'=>$coverageToken,'entry_time'=>$correctionTime,'reason'=>'Unauthorized']);
$coverageCorrectionToken = $hr->request($coverageHrPath,200)->csrf();
$hr->request($correction,422,['csrf'=>$coverageCorrectionToken,'entry_time'=>$correctionTime,'reason'=>'']);
$hr->request($correction,303,['csrf'=>$coverageCorrectionToken,'entry_time'=>$correctionTime,'reason'=>'Corrected by authorized HR']);
$corrected = $db->query("SELECT entry_opened_at,entry_corrected_at FROM daily_reports WHERE id=$coverageId")->fetch();
expect($corrected['entry_opened_at'] === $coverageRecord['entry_opened_at'] && $corrected['entry_corrected_at'] !== null
    && (int) $db->query("SELECT COUNT(*) FROM audit_logs WHERE event='report_entry_time_corrected' AND object_id=$coverageId")->fetchColumn() === 1,
    'authorized correction preserves the immutable timestamp and records audit history');
$returnedDay = $today->modify('-2 days')->format('Y-m-d');
$secondForm = $coverageStaffBrowser->request($editor,200);
expect(preg_match('/name="entry_key" value="([a-f0-9]{32})"/',$secondForm->body(),$secondKey) === 1,'second opening gets its own token');
$coverageStaffBrowser->request($editor,303,array_replace($coveragePost,[
    'entry_key'=>$secondKey[1],'report_date'=>$returnedDay,'additional_information'=>'Historical reporting context',
]));
$returnId = (int) $db->query("SELECT id FROM daily_reports WHERE staff_id=$coverageStaff AND report_date='$returnedDay'")->fetchColumn();
$returnPath = '/supervisor/report?id=' . $returnId;
$returnToken = $anotherReviewer->request($returnPath,200)->csrf();
$anotherReviewer->request($returnPath,303,['csrf'=>$returnToken,'lock_version'=>'1','decision'=>'returned',
    'comments'=>'Please clarify your work','note_to_hr'=>'Private note on returned report']);
$hrReturned = $hr->request('/hr/reports/view?id=' . $returnId,200);
expect($hrReturned->contains('Private note on returned report') && !$hrReturned->contains('Record final HR approval'),
    'HR can read a returned report note without gaining final approval controls');
$hr->request($coveragePage,303,['csrf'=>$coverageHrCsrf,'supervisor_id'=>$otherReviewerId,'assignment_role'=>'remove']);
$anotherReviewer->request($coverageReview,404);
expect($authorizedReviewer->request($coverageReview,200)->contains('Shared decision'), 'primary retains visibility of the ended backup assignment decision');
echo "PASS: departmental supervisors, backup review, immutable backdated entry, mandatory fields, confidential notes and correction audit\n";
