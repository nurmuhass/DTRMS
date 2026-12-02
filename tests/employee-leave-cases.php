<?php
declare(strict_types=1);

use Dtrms\Services\EmployeeLeave;
use Dtrms\Services\PasswordPolicy;

$leaveDeptInsert = $db->prepare("INSERT INTO departments(code,name) VALUES ('EL-WORKFLOW','Employee Leave QA')");
$leaveDeptInsert->execute();
$leaveDept = (int)$db->lastInsertId();
$provisionLeaveUser = $db->prepare("INSERT INTO users(role_id,department_id,staff_id,name,email,password_hash,must_change_password,leave_grade)
    SELECT id,?,?,?,?,?,FALSE,? FROM roles WHERE code=?");
$leavePassword = $newPassword;
$leaveHash = PasswordPolicy::hash($leavePassword);
$leaveClients = $leaveUsers = [];
foreach (['employee'=>'staff','leader'=>'supervisor','head'=>'staff','control'=>'internal_control','outsider'=>'staff'] as $name=>$role) {
    $email = 'leave-' . $name . '@example.test';
    $provisionLeaveUser->execute([$leaveDept,'EL-' . strtoupper($name),ucfirst($name) . ' Leave QA',$email,$leaveHash,
        $name==='employee'?'intermediate':'junior',$role]);
    $leaveUsers[$name] = (int)$db->lastInsertId();
    $leaveClients[$name] = new TestBrowser($argv[1]);
    $loginWith($leaveClients[$name],$email,$leavePassword,303,'/');
}
$emp = $leaveClients['employee'];
$leader = $leaveClients['leader'];
$head = $leaveClients['head'];
$control = $leaveClients['control'];
$outsider = $leaveClients['outsider'];
$verifyLeaveFixture = static function (int $employee,string $date,string $grade='junior',int $days=10,string $amount='0.00') use ($hr): void {
    $profile = '/hr-manager/positions/assign?id=' . $employee;
    $hr->request('/hr-manager/positions/verify?id=' . $employee,303,[
        'csrf'=>$hr->request($profile,200)->csrf(),'effective_from'=>$date,'grade'=>$grade,'annual_days'=>(string)$days,
        'allowance_amount'=>$amount,'reason'=>'Disposable verified fixture',
    ]);
};
$verifyLeaveFixture($leaveUsers['employee'],date('Y-m-d'),'intermediate',15);
$assignEmployeeLeave = '/hr-manager/staff/supervisor?id=' . $leaveUsers['employee'];
$hr->request($assignEmployeeLeave,303,['csrf'=>$hr->request($assignEmployeeLeave,200)->csrf(),
    'supervisor_id'=>$leaveUsers['leader'],'reason'=>'QA reporting structure']);
$editLeaveDepartment = '/hr-manager/departments/edit?id=' . $leaveDept;
$hr->request($editLeaveDepartment,303,['csrf'=>$hr->request($editLeaveDepartment,200)->csrf(),
    'code'=>'EL-WORKFLOW','name'=>'Employee Leave QA','hod_id'=>$leaveUsers['head']]);

$baseLeaveDay = (new DateTimeImmutable(((int)date('Y')+1) . '-01-01'))->modify('next monday');
$leaveDate = static fn (int $offset): string => $baseLeaveDay->modify("+$offset days")->format('Y-m-d');
$leaveInput = static fn (string $type,int $start,int $end): array => [
    'type'=>$type,'start_date'=>$leaveDate($start),'end_date'=>$leaveDate($end),
    'location'=>'Lagos','contact'=>'+234 123456789','additional'=>'Employee provided context','confirmed'=>'1',
];
$getLeave = static function (int $id) use ($db): array {
    $statement = $db->prepare('SELECT * FROM employee_leave_requests WHERE id=?');
    $statement->execute([$id]);
    return $statement->fetch();
};
$postLeave = static function (TestBrowser $client,array $fields,int $expected=303,?int $id=null) use ($getLeave): ?int {
    $path = '/leave/apply' . ($id ? '?id=' . $id : '');
    $form = $client->request($path,200);
    $payload = ['csrf'=>$form->csrf()] + ($id ? ['version'=>(string)$getLeave($id)['version']] : []) + $fields;
    $response = $client->request($path,$expected,$payload);
    if ($expected!==303) return null;
    expect(preg_match('~Location: /leave/view\?id=([0-9]+)~i',$response->headers(),$match)===1,'leave form redirects to saved application');
    return (int)$match[1];
};
$actionLeave = static function (TestBrowser $client,int $id,string $decision,int $status=303,array $extra=[]) use ($getLeave): void {
    $path = '/leave/view?id=' . $id;
    $form = $client->request($path,200);
    $client->request($path,$status,$extra + ['csrf'=>$form->csrf(),'decision'=>$decision,'version'=>(string)$getLeave($id)['version'],
        'comments'=>'Recorded through the actual leave workflow.']);
};

expect($emp->request('/leave',200)->contains('Remaining available days'),'employees have their own balance dashboard');
$postLeave($outsider,$leaveInput('sick',0,1),422);
expect($outsider->contains('assign an active direct supervisor'),'missing reporting line blocks submission');
expect($hr->request('/notifications',200)->contains('reviewer or department is missing'),'HR receives an actionable routing notification');
$holiday = $db->prepare('INSERT INTO work_holidays(holiday_date,name,department_id,created_by) VALUES (?,?,?,?)');
$holiday->execute([$leaveDate(2),'Employee leave holiday fixture',$leaveDept,$managerId]);
$previewLeave = $emp->request('/leave/days?' . http_build_query(['type'=>'annual','start'=>$leaveDate(0),'end'=>$leaveDate(9)]),200,json:true);
expect(json_decode($previewLeave->body(),true)['days']===7,'server excludes one public holiday and the weekend');
$pendingPanel = static function (TestBrowser $browser,string $path,string $role): string {
    $markup = $browser->request($path,200)->body();
    expect(preg_match('~<section[^>]*aria-label="Pending ' . $role . ' Actions"[^>]*>(.*?)</section>~s',$markup,$match)===1,
        'Dashboard has an attention panel for ' . $role);
    return $match[1];
};
expect(str_contains($pendingPanel($head,'/staff','HOD'),"You're all caught up"),'HOD sees an empty queue before receiving leave');
$annual = $postLeave($emp,$leaveInput('annual',0,9)+['working_days'=>'555']);
expect(substr_count($pendingPanel($leader,'/supervisor','Supervisor'),'/leave/view?id=' . $annual . '"')===1,
    'Direct supervisor dashboard shows the pending leave once');
expect(!$outsider->request('/staff',200)->contains('Pending HOD Actions'),'Staff without a department head assignment has no HOD panel');
expect($getLeave($annual)['stage']==='supervisor' && (int)$getLeave($annual)['working_days']===7,'staff workflow starts at supervisor and ignores forged totals');
expect($leader->request('/leave/review',200)->contains('/leave/view?id=' . $annual),'supervisor receives assigned review queue');
expect($leader->request('/notifications',200)->contains('/leave/view?id=' . $annual),'stage notification links to request');
$outsider->request('/leave/view?id=' . $annual,404);
$outsider->request('/leave/document?id=' . $annual,404);
$actionLeave($emp,$annual,'approve',403);
$actionLeave($head,$annual,'approve',403);
$actionLeave($leader,$annual,'return');
expect(!str_contains($pendingPanel($leader,'/supervisor','Supervisor'),'/leave/view?id=' . $annual . '"'),
    'Employee correction is not a supervisor action');
expect($emp->request('/leave/view?id=' . $annual,200)->contains('Correct and resubmit'),'returned leave permits correction');
$db->prepare('UPDATE employee_leave_requests SET reason=? WHERE id=?')->execute(['Legacy reason retained',$annual]);
$postLeave($emp,array_replace($leaveInput('annual',0,9),['additional'=>'Clarified the original application']),303,$annual);
expect($getLeave($annual)['reason']==='Legacy reason retained','Resubmission preserves previously stored reasons.');

expect($getLeave($annual)['stage']==='supervisor','correction with unchanged dates resumes the returning stage');
$actionLeave($leader,$annual,'approve');
$hodPanel = $pendingPanel($head,'/staff','HOD');
expect(str_contains($hodPanel,'1 pending action') && substr_count($hodPanel,'/leave/view?id=' . $annual . '"')===1,
    'HOD attention count and row match');
$actionLeave($head,$annual,'approve');
expect(!str_contains($pendingPanel($head,'/staff','HOD'),'/leave/view?id=' . $annual . '"'),
    'HOD decision removes the item');
$hrInitial = $pendingPanel($hr,'/hr-manager','HR');
expect(str_contains($hrInitial,'Initial HR approval') && str_contains($hrInitial,'/leave/view?id=' . $annual . '"'),
    'Annual leave enters the initial HR queue');
$actionLeave($hr,$annual,'approve');
expect(!str_contains($pendingPanel($hr,'/hr','HR'),'/leave/view?id=' . $annual . '"'),
    'HR cannot see an annual final action while Internal Control is pending');
expect($getLeave($annual)['approved_leave_id']===null
    && $emp->request('/leave/view?id=' . $annual,200)->contains('HR Approved'),'HR approval is visible while compliance is still unaffected');
$controlPending = $control->request('/leave/review',200);
expect($controlPending->contains('Pending Internal Control Review') && $controlPending->contains('1 annual leave applications awaiting review')
    && $controlPending->contains('/leave/view?id=' . $annual) && $controlPending->contains('Entered review'),
    'Internal Control sees the annual review count and direct action');
$initialControlNotice = $db->prepare("SELECT COUNT(*) FROM notification_events WHERE employee_leave_id=? AND user_id=? AND type='leave_action'");
$initialControlNotice->execute([$annual,$leaveUsers['control']]);
expect((int)$initialControlNotice->fetchColumn()===1,'Entering Internal Control publishes a single action notice.');

$actionLeave($control,$annual,'return');
$hrReturn = $pendingPanel($hr,'/hr','HR');
expect(str_contains($hrReturn,'Returned to HR for clarification') && str_contains($hrReturn,'/leave/view?id=' . $annual . '"'),
    'Internal Control return is an HR action');
$afterReturn = $control->request('/leave/review',200);
expect($afterReturn->contains('0 annual leave applications awaiting review') && $afterReturn->contains('Returned to HR for clarification')
    && $afterReturn->contains('/leave/view?id=' . $annual),'Return clears pending and appears in the clarification section.');
expect($getLeave($annual)['stage']==='hr','Internal Control can request HR clarification');
$actionLeave($hr,$annual,'approve');
$actionLeave($control,$annual,'approve');
$hrFinal = $pendingPanel($hr,'/hr','HR');
expect(str_contains($hrFinal,'Continue processing') && str_contains($hrFinal,'/leave/view?id=' . $annual . '"'),
    'Annual final processing appears after Internal Control approval');
$afterCheck = $control->request('/leave/review',200);
expect($afterCheck->contains('0 annual leave applications awaiting review') && $afterCheck->contains('Completed Internal Control Reviews')
    && $afterCheck->contains('/leave/view?id=' . $annual),'Completion clears pending and appears in completed reviews.');
expect($emp->request('/leave/view?id=' . $annual,200)->contains('Internal Control Completed'),'controls completed before final processing');
$actionLeave($control,$annual,'approve',403);
$actionLeave($hr,$annual,'approve');
expect($getLeave($annual)['stage']==='processed' && $getLeave($annual)['payment_status']==='outstanding'
    && $emp->request('/leave/view?id=' . $annual,200)->contains('Not yet paid'),'final processing creates approved leave and shows outstanding annual allowance');
$actionLeave($control,$annual,'outstanding',403);
$actionLeave($emp,$annual,'outstanding',403);
$actionLeave($hr,$annual,'paid',422);
$actionLeave($hr,$annual,'outstanding');
expect($getLeave($annual)['payment_updated_by']===$managerId || (int)$getLeave($annual)['payment_updated_by']===$managerId,
    'authorized HR records outstanding allowances and officer attribution');

$portion = $postLeave($emp,$leaveInput('annual',14,23));
expect((int)$getLeave($portion)['working_days']===8,'employee can reserve the remaining annual entitlement in a separate portion');
$postLeave($emp,$leaveInput('annual',28,28),422);
expect($emp->contains('remaining annual leave balance is 0 days'),'approved and reserved annual leave exhausts entitlement');
$actionLeave($leader,$portion,'reject');
$reopened = $postLeave($emp,$leaveInput('annual',28,28));
$actionLeave($leader,$reopened,'approve');
$actionLeave($head,$reopened,'reject');
$hrRejected = $postLeave($emp,$leaveInput('annual',29,29));
$actionLeave($leader,$hrRejected,'approve');
$actionLeave($head,$hrRejected,'approve');
$actionLeave($hr,$hrRejected,'reject');
expect($getLeave($portion)['stage']==='rejected' && $getLeave($reopened)['stage']==='rejected'
    && $getLeave($hrRejected)['stage']==='rejected','each employee approval stage can record a rejection and release reservations');

$supervisorLeave = $postLeave($leader,$leaveInput('sick',0,0));
expect($getLeave($supervisorLeave)['stage']==='hod','supervisor personal leave starts with the HOD');
$actionLeave($head,$supervisorLeave,'approve');
$actionLeave($hr,$supervisorLeave,'approve');
$actionLeave($control,$supervisorLeave,'approve',403);
expect($getLeave($supervisorLeave)['payment_status']===null,'non-annual leave has no payment tracking');
$actionLeave($hr,$supervisorLeave,'outstanding',403);
$pendingCasual = $postLeave($leader,$leaveInput('casual',112,112));
expect($getLeave($pendingCasual)['stage']==='hod','Unverified supervisor can reserve independent casual leave.');
$hodLeave = $postLeave($head,$leaveInput('official_assignment',0,0));
expect($getLeave($hodLeave)['stage']==='hr','department head personal leave starts with HR even on a staff account');
expect(str_contains($pendingPanel($hr,'/hr','HR'),'Final HR approval'), 'Non-annual leave is labelled as final HR approval');
$actionLeave($hr,$hodLeave,'approve');
expect($getLeave($hodLeave)['stage']==='processed','Non-annual leave ends at HR approval.');

$casual = $postLeave($emp,$leaveInput('casual',35,39));
$postLeave($emp,$leaveInput('casual',42,42),422);
expect($emp->contains('Only 0 Casual leave days'),'five casual days are reserved independently from annual leave');
$actionLeave($emp,$casual,'cancel');
$postLeave($emp,$leaveInput('casual',42,42));
$tooLong = $emp->request('/leave/days?' . http_build_query(['type'=>'maternity','start'=>$leaveDate(70),'end'=>$leaveDate(160)]),422,json:true);
expect($tooLong->contains('maximum duration'),'initial maternity policy enforces a two-calendar-month limit');
expect($hr->request('/leave/policies',200)->contains('maternity-max_months'),'maternity duration is managed by HR');
$control->request('/leave/policies',403);
$control->request('/leave/review?format=xlsx',403);
if (class_exists(\PhpOffice\PhpSpreadsheet\Reader\Xlsx::class)) {
    $workbook = $loadWorkbook($hr->request('/leave/review?employee=' . $leaveUsers['employee'] . '&format=xlsx',200)->body());
    expect($workbook->getActiveSheet()->getTitle()==='Employee leave','authorized HR can export the filtered leave register to Excel');
    $workbook->disconnectWorksheets();
}
if (class_exists(\Dompdf\Dompdf::class)) {
    expect(str_starts_with($hr->request('/leave/review?format=pdf',200)->body(),'%PDF-'),'authorized HR can export the leave register to PDF');
}
$racePeriod = [$leaveInput('annual',49,57),$leaveInput('annual',63,71)];
$raceProcesses = [];
foreach ($racePeriod as $raceApplication) {
    $process = proc_open([PHP_BINARY,__DIR__ . '/employee-leave-race-worker.php',(string)$leaveUsers['employee']],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$streams);
    expect(is_resource($process),'concurrent leave worker starts');
    fwrite($streams[0],json_encode($raceApplication,JSON_THROW_ON_ERROR));
    fclose($streams[0]);
    $raceProcesses[] = [$process,$streams];
}
$raceCounts = [];
foreach ($raceProcesses as [$process,$streams]) {
    $raceCounts[] = trim(stream_get_contents($streams[1]));
    $problem = stream_get_contents($streams[2]);
    fclose($streams[1]);
    fclose($streams[2]);
    expect(proc_close($process)===0 && $problem==='','concurrent request reports a controlled outcome');
}
sort($raceCounts);
expect($raceCounts===['balance blocked','reserved'],'concurrent independent requests cannot reserve more than the remaining balance');

$dayDuty = 84;
$periodDuty = new DateTimeImmutable($leaveDate($dayDuty));
$dutyLeaveDays = [$leaveDate($dayDuty),$leaveDate($dayDuty+2),$leaveDate($dayDuty+4)];
$flexSchedules->change($leaveUsers['employee'],$leaveUsers['employee'],$periodDuty,$dutyLeaveDays,'submit','',false,new DateTimeImmutable());
$employeeCompliance = static fn (): array => $flexMonitor->dashboard(['staff'=>$leaveUsers['employee']],
    $periodDuty,$periodDuty->modify('+6 days'),new DateTimeImmutable())['rows'][0];
$oneDay = $postLeave($emp,$leaveInput('sick',$dayDuty,$dayDuty));
expect((int)$employeeCompliance()['expected']===3,'submitted employee leave does not deduct any expected date');
$actionLeave($leader,$oneDay,'approve');
$actionLeave($head,$oneDay,'approve');
expect((int)$employeeCompliance()['expected']===3,'Upstream approval still leaves compliance unchanged');
$actionLeave($hr,$oneDay,'approve');
expect((int)$employeeCompliance()['expected']===2 && (int)$employeeCompliance()['exempt_days']===1,
    'finalized employee leave exempts exactly one selected workday');
$nonAnnualNotices = $db->prepare("SELECT COUNT(*) FROM notification_events WHERE employee_leave_id=?
    AND user_id=? AND type='leave_action'");
$nonAnnualNotices->execute([$oneDay,$leaveUsers['control']]);
expect((int)$nonAnnualNotices->fetchColumn()===0,'A non-annual application never creates an Internal Control action notice.');

$actionLeave($hr,$oneDay,'cancel');
expect((int)$employeeCompliance()['expected']===3,'cancelled finalized leave restores the previously expected day');

$policyForm = $hr->request('/leave/policies',200);
$hr->request('/leave/policies',303,['csrf'=>$policyForm->csrf(),'code'=>'sick','document_required'=>'1','internal_review'=>'1',
    'eligible_grades'=>['senior','intermediate','junior']]);
$withDocument = $leaveInput('sick',98,98);
$postLeave($emp,$withDocument,422);
expect($emp->contains('Attach the supporting document'),'policy requires a supporting document on the server');
$samplePng = tempnam(sys_get_temp_dir(),'dtrms-leave-');
try {
    imagepng(imagecreatetruecolor(2,2),$samplePng);
    $uploaded = $emp->request('/leave/apply',303,['csrf'=>$emp->request('/leave/apply',200)->csrf(),
        'document'=>new CURLFile($samplePng,'image/png','document.png')]+$withDocument,multipart:true);
    expect(preg_match('~Location: /leave/view\?id=([0-9]+)~i',$uploaded->headers(),$documentMatch)===1,'required document uploads successfully');
    $documentLeaveId = (int)$documentMatch[1];
    $docPath = '/leave/document?id=' . $documentLeaveId;
    expect($emp->request($docPath,200)->body()===file_get_contents($samplePng),'employee downloads the private leave document');
    $outsider->request($docPath,404);
    $actionLeave($leader,$documentLeaveId,'approve');
    $actionLeave($head,$documentLeaveId,'approve');
    $control->request($docPath,404);
    $actionLeave($hr,$documentLeaveId,'approve');
    expect($getLeave($documentLeaveId)['stage']==='processed','Non-annual leave ignores the legacy Internal Control setting.');
} finally {
    unlink($samplePng);
}
$legacyNonAnnual = $postLeave($emp,$leaveInput('official_assignment',119,119));
$actionLeave($leader,$legacyNonAnnual,'approve');
$actionLeave($head,$legacyNonAnnual,'approve');
$legacyVersion = (int)$getLeave($legacyNonAnnual)['version']+1;
$db->prepare("UPDATE employee_leave_requests SET stages=JSON_ARRAY('supervisor','hod','hr','control','final'),stage='control',version=? WHERE id=?")
    ->execute([$legacyVersion,$legacyNonAnnual]);
$db->prepare("INSERT INTO employee_leave_history (request_id,revision,request_version,actor_id,actor_role,stage,action)
        VALUES (?,1,?,?,'hr_manager','hr','approve')")
    ->execute([$legacyNonAnnual,$legacyVersion,$managerId]);
$actionLeave($control,$legacyNonAnnual,'approve',403);
$actionLeave($hr,$legacyNonAnnual,'reroute');
expect($getLeave($legacyNonAnnual)['stage']==='processed','Authorized repair finalizes legacy non-annual leave using its prior HR decision');
$historyRows = (new \Dtrms\Services\EmployeeLeave($db,new \Dtrms\Services\LeaveAttachments(''),
    new \Dtrms\Services\EmployeeLeaveCalendar($db)))->history($legacyNonAnnual);
expect(count(array_filter($historyRows,static fn (array $entry): bool => $entry['stage']==='hr' && $entry['action']==='approve'))===1
    && end($historyRows)['action']==='route_corrected','Legacy correction keeps one HR decision and adds audit history');
$restoreOfficerLeave = $db->prepare("INSERT IGNORE INTO role_permissions(role_id,permission_id)
    SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='hr_officer' AND p.code='employee_leave_hr'");
$restoreOfficerLeave->execute();
$actionLeave($officerBrowser,$annual,'outstanding',403);
$leaveBalancePage = '/leave/balances?' . http_build_query(['department'=>$leaveDept,'year'=>$baseLeaveDay->format('Y')]);
expect($hr->request($leaveBalancePage,200)->contains('Employee Leave QA') && $hr->contains('Annual leave'),'HR can review balances by department and year');
$control->request($leaveBalancePage,200);
$control->request('/leave/view?id=' . $annual,200);
expect($control->contains('Remaining available days') && !$control->contains('name="payment_reference"'),
    'Internal Control sees balance contributors while payment actions remain unavailable');
expect($control->request('/leave/review?' . http_build_query(['q'=>'EL-EMPLOYEE','status'=>'rejected']),200)->contains('/leave/view?id=' . $hrRejected),
    'Internal Control searches historical rejected applications by staff ID');
foreach ([$hr,$officerBrowser,$control] as $office) {
    $office->request('/leave',303,location:'/leave/review');
    $office->request('/leave/apply',403);
    $office->request('/leave/days',403);
    $office->request('/leave/apply',403,['csrf'=>$office->request('/leave/review',200)->csrf()]+$leaveInput('casual',0,0));
}
$provisionLeaveUser->execute([$leaveDept,'EL-BACKUP','Backup Leave QA','leave-backup@example.test',$leaveHash,'junior','supervisor']);
$backupLeaveId = (int)$db->lastInsertId();
$backupLeave = new TestBrowser($argv[1]);
$loginWith($backupLeave,'leave-backup@example.test',$leavePassword,303,'/');
$db->prepare("INSERT INTO department_supervisors(department_id,supervisor_id,assignment_role,assigned_by) VALUES (?,?,'backup',?)")
    ->execute([$leaveDept,$backupLeaveId,$managerId]);
expect($backupLeave->request('/leave/review',200)->contains('/leave/view?id=' . $annual),
    'Dept backup sees the same authorized application');
expect($backupLeave->request('/leave/view?id=' . $oneDay,200)->contains('Schedule and duty during requested leave'),
    'Backup with scope sees per-date duty details');
$actionLeave($backupLeave,$annual,'approve',403);
$futureDuty = $postLeave($emp,$leaveInput('official_assignment',$dayDuty+1,$dayDuty+2));
$dayView = $backupLeave->request('/leave/view?id=' . $futureDuty,200);
expect($dayView->contains('>Scheduled<') && $dayView->contains('>Not Scheduled<')
    && $dayView->contains('>Pending Leave<'),'Leave dates distinguish selected from unselected scheduled days.');

$past = new DateTimeImmutable('monday last week');
$shown = $postLeave($emp,array_replace($leaveInput('official_assignment',0,0),[
    'start_date'=>$past->format('Y-m-d'),'end_date'=>$past->modify('+2 days')->format('Y-m-d'),
]));
$db->prepare("INSERT INTO daily_reports(staff_id,department_id,report_date,content,status,arrival_time,work_start_time)
    VALUES (?,?,?,'Disposable attendance record','submitted','08:00','08:30')")
    ->execute([$leaveUsers['employee'],$leaveDept,$past->format('Y-m-d')]);
$db->prepare("INSERT INTO staff_absence_requests(staff_id,department_id,scheduled_date,submitted_by,reason,status,decided_by,decided_at)
    VALUES (?,?,?,?,'Verified disposable absence','approved',?,CURRENT_TIMESTAMP)")
    ->execute([$leaveUsers['employee'],$leaveDept,$past->modify('+1 day')->format('Y-m-d'),$leaveUsers['leader'],$managerId]);
$detail = $backupLeave->request('/leave/view?id=' . $shown,200);
expect($detail->contains('On Duty (reported)') && $detail->contains('Not on Duty (approved absence)')
    && $detail->contains('Attendance unavailable'),'Duty labels distinguish reports, approved absence and missing evidence.');
$head->request('/logout',303,['csrf'=>$head->request('/',200)->csrf()],'/login');
$head->request('/leave',303,location:'/login');
$loginWith($head,'leave-head@example.test',$leavePassword,303,'/');

$control->request('/logout',405);
$control->request('/logout',403,['csrf'=>'invalid']);
$control->request('/logout',303,['csrf'=>$control->request('/',200)->csrf()],'/login');
$control->request('/leave/review',303,location:'/login');
$loginWith($control,'leave-control@example.test',$leavePassword,303,'/');

if ($smtpPort !== false && $smtpPort !== '') {
    $deliveryPolicy = array_replace($storedSettings->configuration(),[
        'smtp_host'=>'127.0.0.1','smtp_port'=>(int)$smtpPort,'smtp_encryption'=>'tls','email_from'=>'leave-qa@example.test',
    ]);
    $leaveTransport = new \Dtrms\Services\SmtpDelivery($deliveryPolicy,[
        'base_url'=>'https://dtrms.example.test','relay_host'=>'127.0.0.1','username'=>'','password'=>'',
        'ca_file'=>getenv('DTRMS_TEST_SMTP_CA_FILE') ?: '',
    ]);
    (new \Dtrms\Models\EmailQueue($db))->drain(static fn (array $event): string =>
        ((int)$event['employee_leave_id']===$annual && $event['email']==='leave-employee@example.test')
            ? $leaveTransport->send($event) : 'smtp_retryable',500);
    $leaveJournal = array_map(static fn (string $line): array => json_decode($line,true,32,JSON_THROW_ON_ERROR),
        file(getenv('DTRMS_TEST_SMTP_JOURNAL'),FILE_IGNORE_NEW_LINES));
    $weeklyLeaveUrl = '/leave/view?id=' . $annual;
    expect(count(array_filter($leaveJournal,static fn (array $record): bool => $record['recipient']==='leave-employee@example.test'
        && $record['result']==='250 Accepted' && (str_contains($record['message'],$weeklyLeaveUrl)
            || str_contains(quoted_printable_decode($record['message']),$weeklyLeaveUrl))))>0,
        'local TLS SMTP accepted a real leave progress message with its direct application link');
}
echo "PASS: employee, supervisor and HOD leave routes, actual staged reviews, returns and rejections, reservations, holiday calculation, outstanding allowances, notifications and exports\n";
