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
    'type'=>$type,'start_date'=>$leaveDate($start),'end_date'=>$leaveDate($end),'reason'=>'Request follows the department leave procedure.',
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
$annual = $postLeave($emp,$leaveInput('annual',0,9)+['working_days'=>'555']);
expect($getLeave($annual)['stage']==='supervisor' && (int)$getLeave($annual)['working_days']===7,'staff workflow starts at supervisor and ignores forged totals');
expect($leader->request('/leave/review',200)->contains('/leave/view?id=' . $annual),'supervisor receives assigned review queue');
expect($leader->request('/notifications',200)->contains('/leave/view?id=' . $annual),'stage notification links to request');
$outsider->request('/leave/view?id=' . $annual,404);
$outsider->request('/leave/document?id=' . $annual,404);
$actionLeave($emp,$annual,'approve',403);
$actionLeave($head,$annual,'approve',403);
$actionLeave($leader,$annual,'return');
expect($emp->request('/leave/view?id=' . $annual,200)->contains('Correct and resubmit'),'returned leave permits correction');
$postLeave($emp,array_replace($leaveInput('annual',0,9),['additional'=>'Clarified the original application']),303,$annual);
expect($getLeave($annual)['stage']==='supervisor','correction with unchanged dates resumes the returning stage');
$actionLeave($leader,$annual,'approve');
$actionLeave($head,$annual,'approve');
$actionLeave($hr,$annual,'approve');
expect($getLeave($annual)['approved_leave_id']===null
    && $emp->request('/leave/view?id=' . $annual,200)->contains('HR Approved'),'HR approval is visible while compliance is still unaffected');
expect($control->request('/leave/review',200)->contains('/leave/view?id=' . $annual),'Internal Control sees pending checking');
$actionLeave($control,$annual,'return');
expect($getLeave($annual)['stage']==='hr','Internal Control can request HR clarification');
$actionLeave($hr,$annual,'approve');
$actionLeave($control,$annual,'approve');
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
$actionLeave($control,$supervisorLeave,'approve');
$actionLeave($hr,$supervisorLeave,'approve');
expect($getLeave($supervisorLeave)['payment_status']===null,'non-annual leave has no payment tracking');
$actionLeave($hr,$supervisorLeave,'outstanding',403);
$pendingCasual = $postLeave($leader,$leaveInput('casual',112,112));
expect($getLeave($pendingCasual)['stage']==='hod','Unverified supervisor can reserve independent casual leave.');
$hodLeave = $postLeave($head,$leaveInput('official_assignment',0,0));
expect($getLeave($hodLeave)['stage']==='hr','department head personal leave starts with HR even on a staff account');
$actionLeave($hr,$hodLeave,'approve');
$actionLeave($control,$hodLeave,'approve');
$actionLeave($hr,$hodLeave,'approve');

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
$actionLeave($hr,$oneDay,'approve');
$actionLeave($control,$oneDay,'approve');
expect((int)$employeeCompliance()['expected']===3,'partially processed request still leaves compliance unchanged');
$actionLeave($hr,$oneDay,'approve');
expect((int)$employeeCompliance()['expected']===2 && (int)$employeeCompliance()['exempt_days']===1,
    'finalized employee leave exempts exactly one selected workday');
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
    $actionLeave($hr,$documentLeaveId,'approve');
    expect($control->request($docPath,200)->body()===file_get_contents($samplePng),'Internal Control can review the private attachment at their stage');
} finally {
    unlink($samplePng);
}
$restoreOfficerLeave = $db->prepare("INSERT IGNORE INTO role_permissions(role_id,permission_id)
    SELECT r.id,p.id FROM roles r CROSS JOIN permissions p WHERE r.code='hr_officer' AND p.code='employee_leave_hr'");
$restoreOfficerLeave->execute();
$actionLeave($officerBrowser,$annual,'outstanding',403);
$leaveBalancePage = '/leave/balances?' . http_build_query(['department'=>$leaveDept,'year'=>$baseLeaveDay->format('Y')]);
expect($hr->request($leaveBalancePage,200)->contains('Employee Leave QA') && $hr->contains('Annual leave'),'HR can review balances by department and year');
$control->request($leaveBalancePage,403);
$actionLeave($hr,$documentLeaveId,'reroute');
expect($getLeave($documentLeaveId)['stage']==='supervisor'
    && $emp->request('/leave/view?id=' . $documentLeaveId,200)->contains('Rerouted'),
    'authorized rerouting restarts approvals and preserves the previous review history');
$actionLeave($leader,$documentLeaveId,'approve');
$actionLeave($head,$documentLeaveId,'approve');
$actionLeave($officerBrowser,$documentLeaveId,'approve');
expect($getLeave($documentLeaveId)['stage']==='control','ordinary HR approval is separate from payment permission');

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
