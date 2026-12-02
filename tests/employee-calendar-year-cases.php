<?php
declare(strict_types=1);

// Loaded by authentication.php against a disposable schema.
use Dtrms\Services\EmployeeLeaveCalendar;

$yearEmployee = $employeePositionId;
$calendarYear = (int)$baseLeaveDay->format('Y');
$nextYear = $calendarYear+1;
$yearCalendar = new EmployeeLeaveCalendar($db);
$gradeBalances = [];
foreach (['senior','intermediate','junior'] as $grade) {
    $gradeBalances[] = $yearCalendar->balanceAt($yearEmployee,$grade,'casual',$calendarYear,"$calendarYear-01-01")['entitlement'];
}
$initialCasualPolicy=$yearCalendar->policy('casual',"$calendarYear-01-01");
expect($gradeBalances===[5,5,5] && array_map('intval',[$initialCasualPolicy['senior_days'],
    $initialCasualPolicy['intermediate_days'],$initialCasualPolicy['junior_days']])===[5,5,5],
    'casual leave starts at five days in every category');
$firstOpening = $db->prepare('SELECT * FROM employee_leave_years WHERE user_id=? AND leave_year=?');
$firstOpening->execute([$yearEmployee,$calendarYear]);
$oldOpening = $firstOpening->fetch();
expect($oldOpening['finalized_at']===null,'advance requests keep a provisional opening record');
$yearCalendar->openYear($yearEmployee,'junior',$calendarYear,$calendarYear);
$firstOpening->execute([$yearEmployee,$calendarYear]);
$oldOpening = $firstOpening->fetch();
expect($oldOpening['finalized_at']!==null,'opening terms are fixed when the calendar year begins');
expect((int)$oldOpening['opening_annual']===15 && (int)$oldOpening['opening_casual']===5,'opening year records both applicable entitlements');
$nextBalance = $yearCalendar->balanceAt($yearEmployee,'junior','annual',$nextYear,"$nextYear-01-01");
expect($nextBalance['entitlement']===20 && $nextBalance['taken']===0 && $nextBalance['pending']===0,
    'January starts with a new annual balance and zero default carry-forward');
$yearCalendar->initializeYear($nextYear,100);
$firstOpening->execute([$yearEmployee,$nextYear]);
$newOpening = $firstOpening->fetch();
$firstOpening->execute([$yearEmployee,$calendarYear]);
expect((int)$newOpening['opening_annual']===20 && (int)$newOpening['opening_casual']===6 && $firstOpening->fetch()===$oldOpening,
    'rollover records the new effective annual and casual terms and preserves the prior record');
expect($positionEmployee->request('/leave?year=' . $calendarYear,200)->contains('Calendar-year transactions'),'employee can review an earlier ledger');
$ledger = $db->prepare('SELECT t.reserved_delta,t.approved_delta,h.actor_role FROM employee_leave_year_transactions t
    JOIN employee_leave_history h ON h.id=t.history_id WHERE h.request_id=? ORDER BY h.id');
$ledger->execute([$snapshotId]);
$entries = $ledger->fetchAll();
expect(count($entries)===2 && (int)$entries[0]['reserved_delta']===3 && $entries[0]['actor_role']==='staff'
    && (int)$entries[1]['reserved_delta']===-3 && (int)$entries[1]['approved_delta']===3 && $entries[1]['actor_role']==='hr_manager',
    'ledger records the three-day reservation and final approval conversion with actor roles');

$actionLeave($leader,$promotedLeave,'approve');
$actionLeave($head,$promotedLeave,'approve');
$actionLeave($hr,$promotedLeave,'approve');
$actionLeave($control,$promotedLeave,'approve');
$actionLeave($hr,$promotedLeave,'return');
$postLeave($positionEmployee,$leaveInput('annual',154,154),303,$promotedLeave);
expect($getLeave($promotedLeave)['stage']==='final','final HR return can be corrected and resumes final processing');
$actionLeave($hr,$promotedLeave,'approve');
$finance = $db->prepare('SELECT * FROM employee_annual_allowances WHERE user_id=? AND leave_year=?');
$finance->execute([$yearEmployee,$calendarYear]);
$register = $finance->fetch();
expect((int)$register['request_id']===$snapshotId && $register['amount']==='31500.00' && $register['status']==='outstanding',
    'two processed applications create one unscaled annual allowance using the designated request snapshot');
$actionLeave($officerBrowser,$snapshotId,'adjust',403,['amount'=>'31500.00']);
$actionLeave($hr,$snapshotId,'adjust',409,['amount'=>'31500.01','comments'=>'Attempted unsupported override in the disposable test']);
$actionLeave($hr,$snapshotId,'paid',303,['payment_date'=>date('Y-m-d'),'payment_reference'=>'QA-PAID-ONLY','comments'=>'Disposable payment-status verification']);
$finance->execute([$yearEmployee,$calendarYear]);
$paid = $finance->fetch();
expect($paid['status']==='paid' && $paid['payment_reference']==='QA-PAID-ONLY' && $paid['amount']==='31500.00'
    && (int)$paid['recorded_by']===$managerId && $paid['payment_date']===date('Y-m-d')
    && $getLeave($snapshotId)['allowance_amount']==='31500.00'
    && isset(json_decode($paid['position_terms'],true,16,JSON_THROW_ON_ERROR)['leave_policy_effective_from']),
    'paid register preserves original position and leave policy versions after an unsupported amount change is rejected');
expect($positionEmployee->request('/notifications',200)->contains('annual leave allowance payment status was updated'),
    'employee receives the allowance status notification');
$actionLeave($hr,$promotedLeave,'paid',409,['payment_date'=>date('Y-m-d'),'payment_reference'=>'QA-DUPLICATE','comments'=>'Duplicate attempt']);
$finance->execute([$yearEmployee,$calendarYear]);
expect($finance->fetch()===$paid && $positionEmployee->request('/leave/view?id=' . $promotedLeave,200)->contains('payment has already been recorded'),
    'second portion cannot pay twice or change the settled amount');

$actionLeave($officerBrowser,$snapshotId,'adjust',403,['amount'=>'33000.50']);
$actionLeave($hr,$snapshotId,'adjust',422,['amount'=>'33000.50','comments'=>'']);
$actionLeave($hr,$snapshotId,'outstanding',409,['comments'=>'Cannot reset a settled payment']);
$actionLeave($hr,$snapshotId,'paid',409,['payment_date'=>date('Y-m-d'),'payment_reference'=>'QA-REWRITE']);
$correctionDate=(new DateTimeImmutable('+1 day'))->format('Y-m-d');
$actionLeave($hr,$snapshotId,'adjust',303,['amount'=>'33000.50','effective_from'=>$correctionDate,'comments'=>'Authorized correction of the recorded allowance']);
$correction=$db->prepare('SELECT * FROM employee_annual_allowance_corrections WHERE user_id=? AND leave_year=?');
$correction->execute([$yearEmployee,$calendarYear]);
$entry=$correction->fetch();
expect($entry['previous_amount']==='31500.00' && $entry['corrected_amount']==='33000.50'
    && $entry['effective_from']===$correctionDate && (int)$entry['recorded_by']===$managerId
    && $entry['reason']==='Authorized correction of the recorded allowance','settled correction keeps decimal amounts, effective date and responsible HR officer');
$finance->execute([$yearEmployee,$calendarYear]);
expect($finance->fetch()===$paid && $positionEmployee->request('/leave/view?id=' . $snapshotId,200)->contains('Allowance correction history'),
    'settled allowance correction preserves the original payment and appears in history');
$employeeBeforePositionChange=$db->prepare('SELECT role_id,department_id,staff_id,email,is_active FROM users WHERE id=?');
$employeeBeforePositionChange->execute([$yearEmployee]);
$originalAccount=$employeeBeforePositionChange->fetch();
$hr->request($positionAssign,303,['csrf'=>$hr->request($positionAssign,200)->csrf(),'position'=>(int)$catalog['Senior Manager']['id'],
    'effective_from'=>$leaveDate(161),'reason'=>'Promotion after the annual allowance was processed']);
$employeeBeforePositionChange->execute([$yearEmployee]);
expect($employeeBeforePositionChange->fetch()===$originalAccount,'position changes preserve account and department fields');
$finance->execute([$yearEmployee,$calendarYear]);
expect($finance->fetch()===$paid,'position change after settlement creates no new allowance and preserves the original record');
expect($hr->request('/hr-manager/positions',200)->contains('/hr-manager/submissions/holidays')
    && $hr->request('/hr-manager/submissions/holidays',200)->contains('Non-working holidays'),'HR can open the existing audited holiday calendar from position management');

$policyDateNext = "$nextYear-01-01";
$policyTokenYear = $hr->request('/leave/policies',200)->csrf();
$hr->request('/leave/policies',303,['csrf'=>$policyTokenYear,'code'=>'annual','label'=>'Annual leave','senior_days'=>'20',
    'intermediate_days'=>'15','junior_days'=>'10','carry_forward_days'=>'3','overdraw_days'=>'2','max_past_days'=>'0',
    'effective_from'=>$policyDateNext,'internal_review'=>'1','allowance'=>'1','consumes_balance'=>'1',
    'eligible_grades'=>['senior','intermediate','junior']]);
$withCarry = $yearCalendar->balanceAt($yearEmployee,'junior','annual',$nextYear,$policyDateNext);
expect($withCarry['entitlement']===23 && $withCarry['requestable']===25,
    'explicit effective carry-forward and authorized overdraft apply only under the selected annual policy');
$firstOpening->execute([$yearEmployee,$calendarYear]);
expect($firstOpening->fetch()===$oldOpening,'new policy preserves earlier year opening data');
$hr->request('/leave/policies',303,['csrf'=>$policyTokenYear,'code'=>'annual','label'=>'Annual leave','senior_days'=>'20',
    'intermediate_days'=>'15','junior_days'=>'10','prorate'=>'1','effective_from'=>($nextYear+1) . '-01-01',
    'internal_review'=>'1','allowance'=>'1','consumes_balance'=>'1','eligible_grades'=>['senior','intermediate','junior']]);
$prorateYear=$nextYear+1;
$provisionLeaveUser->execute([$leaveDept,'LEAVE-HALF','Midyear Leave Fixture','leave-half@example.test',$leaveHash,'senior','staff']);
$halfEmployee=(int)$db->lastInsertId();
$db->prepare('UPDATE users SET created_at=? WHERE id=?')->execute(["$prorateYear-07-01 08:00:00",$halfEmployee]);
$verifyLeaveFixture($halfEmployee,"$prorateYear-07-01",'senior',20);
$prorated=$yearCalendar->balanceAt($halfEmployee,'senior','annual',$prorateYear,"$prorateYear-07-01");
expect($prorated['entitlement']===10,'enabled proration weights calendar days after employment starts');

$maternityStart=$leaveDate(0);
$maternityEnd=EmployeeLeaveCalendar::monthLimit($maternityStart,2);
$maternityPreview=$emp->request('/leave/days?' . http_build_query(['type'=>'maternity','start'=>$maternityStart,'end'=>$maternityEnd]),200,json:true);
$maternity=json_decode($maternityPreview->body(),true,16,JSON_THROW_ON_ERROR);
expect($maternity['calendar_days']>(int)$maternity['days'] && $maternity['days']===array_sum($yearCalendar->days($maternityStart,$maternityEnd,$leaveDept)),
    'two-month maternity preview separates date-span days from working days');

$conflictDate=$leaveDate(140);
$conflictWeek=new DateTimeImmutable($conflictDate);
$flexSchedules->change($yearEmployee,$yearEmployee,$conflictWeek,[$conflictDate,$leaveDate(143),$leaveDate(144)],
    'submit','',false,new DateTimeImmutable());
$beforeLeaveConflict=$flexMonitor->dashboard(['staff'=>$yearEmployee],$conflictWeek,$conflictWeek->modify('+6 days'),new DateTimeImmutable())['rows'][0];
expect((int)$beforeLeaveConflict['expected']===2,'approved leave exempts only the scheduled day in its range');
$conflictAbsenceForm=$leader->request('/absences',200);
$leader->request('/absences',303,['csrf'=>$conflictAbsenceForm->csrf(),'staff'=>$yearEmployee,'date'=>$conflictDate,
    'action'=>'save','reason'=>'Disposable concurrent exemption review','note'=>'Approved leave also covers this date.']);
$overlappingAbsence=(int)$db->query('SELECT MAX(id) FROM staff_absence_requests')->fetchColumn();
$overlapPath='/absences?id=' . $overlappingAbsence;
$hr->request($overlapPath,303,['csrf'=>$hr->request($overlapPath,200)->csrf(),'action'=>'approve']);
$combined=$flexMonitor->dashboard(['staff'=>$yearEmployee],$conflictWeek,$conflictWeek->modify('+6 days'),new DateTimeImmutable())['rows'][0];
expect((int)$combined['expected']===2 && (int)$combined['exempt_days']===1 && (int)$combined['absence_days']===0,
    'approved leave and absence on the same scheduled date deduct one day');

$db->prepare('UPDATE users SET future_reports_through=? WHERE id=?')->execute([$conflictDate,$yearEmployee]);
$reportPage=$positionEmployee->request('/staff/reports/edit',200);
expect(preg_match('/name="entry_key" value="([a-f0-9]+)"/',$reportPage->body(),$formNonce)===1,'conflict report opens with a valid form token');
$positionEmployee->request('/staff/reports/edit',303,array_replace($complete,['csrf'=>$reportPage->csrf(),'entry_key'=>$formNonce[1],
    'report_date'=>$conflictDate,'additional_information'=>'Disposable report-versus-leave validation']));
$checkConflict=$db->prepare('SELECT COUNT(*) FROM employee_leave_report_conflicts WHERE leave_id=?');
$checkConflict->execute([$getLeave($snapshotId)['approved_leave_id']]);
expect((int)$checkConflict->fetchColumn()===1 && $hr->request('/leave/view?id=' . $snapshotId,200)->contains('Reports on approved leave dates'),
    'filing on an approved scheduled leave date preserves the report and flags it for HR');
$correctionCycle=$postLeave($positionEmployee,$leaveInput('official_assignment',175,175));
$actionLeave($leader,$correctionCycle,'approve');
$actionLeave($head,$correctionCycle,'return');
$postLeave($positionEmployee,$leaveInput('official_assignment',175,175),303,$correctionCycle);
expect($getLeave($correctionCycle)['stage']==='hod','HOD correction returns to the HOD stage');
$actionLeave($head,$correctionCycle,'approve');
$actionLeave($hr,$correctionCycle,'return');
$postLeave($positionEmployee,$leaveInput('official_assignment',175,175),303,$correctionCycle);
expect($getLeave($correctionCycle)['stage']==='hr','HR correction returns to the HR approval stage');
$actionLeave($hr,$correctionCycle,'approve');
$actionLeave($control,$correctionCycle,'reject',403);
$actionLeave($control,$correctionCycle,'approve');
$actionLeave($hr,$correctionCycle,'reject',422,['comments'=>'']);
$actionLeave($hr,$correctionCycle,'reject');
expect($getLeave($correctionCycle)['stage']==='rejected' && !$getLeave($correctionCycle)['approved_leave_id'],
    'final processing can reject with a reason before creating any approved exemption');
expect($hr->request('/leave/review?year=' . $calendarYear . '&employee=' . $yearEmployee,200)->contains('Position Fixture'),
    'HR calendar-year filtering finds affected requests');
$hr->request('/leave/policies',303,['csrf'=>$policyTokenYear,'code'=>'other','label'=>'Other authorized leave',
    'max_past_days'=>'0','max_future_days'=>'0','effective_from'=>date('Y-m-d'),'internal_review'=>'1',
    'eligible_grades'=>['senior','intermediate','junior']]);
foreach (['-7 days','+7 days'] as $offset) {
    $outside=(new DateTimeImmutable($offset))->format('Y-m-d');
    $window=$emp->request('/leave/days?' . http_build_query(['type'=>'other','start'=>$outside,'end'=>$outside]),422,json:true);
    expect($window->contains('permitted application window'),'effective filing policy validates past and future dates on the server');
}
$controlAnnual = $control->request('/leave/view?id=' . $snapshotId,200);
expect(!$controlAnnual->contains('QA-PAID-ONLY') && !$controlAnnual->contains('Allowance correction history'),
    'Internal Control sees approval history without settlement details');
$control->request('/leave/review?payment=paid',403);
$financeFilter='/leave/review?year=' . $calendarYear . '&employee=' . $yearEmployee;
$settlements=$hr->request($financeFilter . '&payment=paid',200);
expect($settlements->contains('/leave/view?id=' . $snapshotId . '"') && !$settlements->contains('/leave/view?id=' . $promotedLeave . '"'),
    'paid filter shows only the designated settlement for each employee-year');
if (class_exists(\PhpOffice\PhpSpreadsheet\Reader\Xlsx::class)) {
    $financeWorkbook=$loadWorkbook($hr->request($financeFilter . '&format=xlsx',200)->body());
    $financeRows=array_column(array_slice($financeWorkbook->getActiveSheet()->toArray(),4),null,0);
    expect($financeRows[$snapshotId][9]==='paid' && $financeRows[$snapshotId][10]==='31500.00'
        && $financeRows[$promotedLeave][9]==='covered' && $financeRows[$promotedLeave][10]===null,
        'Excel includes the actual settled decimal exactly once and distinguishes covered portions');
    $financeWorkbook->disconnectWorksheets();
}
$provisionLeaveUser->execute([$leaveDept,'EL-NOCARRY','New Year Hire Fixture','leave-nocarry@example.test',$leaveHash,'senior','staff']);
$newYearHire=(int)$db->lastInsertId();
$db->prepare('UPDATE users SET created_at=? WHERE id=?')->execute(["$nextYear-01-01 08:00:00",$newYearHire]);
$verifyLeaveFixture($newYearHire,"$nextYear-01-01",'senior',20);
expect($yearCalendar->balanceAt($newYearHire,'senior','annual',$nextYear,"$nextYear-01-01")['entitlement']===20,
    'new employee cannot carry unearned prior-year entitlement');
$moneyColumns=$db->query("SELECT TABLE_NAME,COLUMN_NAME,DATA_TYPE,NUMERIC_SCALE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='employee_position_versions' AND COLUMN_NAME='allowance_amount')
    OR (TABLE_NAME='employee_annual_allowances' AND COLUMN_NAME='amount')
    OR (TABLE_NAME='employee_annual_allowance_corrections' AND COLUMN_NAME='corrected_amount'))")->fetchAll();
expect(count($moneyColumns)===3 && count(array_filter($moneyColumns,
    static fn(array $column): bool=>$column['DATA_TYPE']==='decimal' && (int)$column['NUMERIC_SCALE']===2))===3,
    'position, settlement and correction amounts are DECIMAL with two fractional places');
$ordinaryCasual=$postLeave($positionEmployee,$leaveInput('casual',182,182));
$actionLeave($leader,$ordinaryCasual,'approve');
$actionLeave($head,$ordinaryCasual,'approve');
$actionLeave($hr,$ordinaryCasual,'approve');
$actionLeave($control,$ordinaryCasual,'approve');
$actionLeave($hr,$ordinaryCasual,'approve');
expect($getLeave($ordinaryCasual)['payment_status']===null && $getLeave($ordinaryCasual)['allowance_amount']===null,
    'fully processed casual leave creates neither a quoted nor a settled allowance');
$finance->execute([$yearEmployee,$calendarYear]);
expect($finance->fetch()===$paid,'casual final processing leaves the annual settlement intact');
$rejectionWeek=new DateTimeImmutable($leaveDate(175));
$flexSchedules->change($yearEmployee,$yearEmployee,$rejectionWeek,[$leaveDate(175),$leaveDate(177),$leaveDate(179)],
    'submit','',false,new DateTimeImmutable());
$rejectionCompliance=$flexMonitor->dashboard(['staff'=>$yearEmployee],$rejectionWeek,$rejectionWeek->modify('+6 days'),new DateTimeImmutable())['rows'][0];
expect((int)$rejectionCompliance['expected']===3 && (int)$rejectionCompliance['exempt_days']===0,
    'rejected leave does not exempt a scheduled workday');
$provisionLeaveUser->execute([$leaveDept,'EL-CROSSYEAR','Cross-year Financial Fixture','leave-crossyear@example.test',$leaveHash,'junior','staff']);
$crossYearEmployee=(int)$db->lastInsertId();
$crossYearPortal=new TestBrowser($argv[1]);
$loginWith($crossYearPortal,'leave-crossyear@example.test',$leavePassword,303,'/');
$crossAssignment='/hr-manager/staff/supervisor?id=' . $crossYearEmployee;
$hr->request($crossAssignment,303,['csrf'=>$hr->request($crossAssignment,200)->csrf(),'supervisor_id'=>$leaveUsers['leader'],
    'reason'=>'Disposable cross-year allowance supervisor']);
$crossPosition='/hr-manager/positions/assign?id=' . $crossYearEmployee;
$hr->request($crossPosition,303,['csrf'=>$hr->request($crossPosition,200)->csrf(),'position'=>(int)$catalog['Officer II']['id'],
    'effective_from'=>date('Y-m-d'),'reason'=>'Disposable cross-year allowance position']);
$crossLeave=$postLeave($crossYearPortal,array_replace($leaveInput('annual',0,0),['start_date'=>"$calendarYear-12-27",'end_date'=>"$nextYear-01-05"]));
$actionLeave($leader,$crossLeave,'approve');
$actionLeave($head,$crossLeave,'approve');
$actionLeave($hr,$crossLeave,'approve');
$actionLeave($control,$crossLeave,'approve');
$actionLeave($hr,$crossLeave,'approve');
$actionLeave($hr,$crossLeave,'paid',303,['payment_date'=>date('Y-m-d'),'payment_reference'=>'QA-CROSS-YEAR','comments'=>'Disposable cross-year payment']);
$crossDays=$db->prepare('SELECT leave_year FROM employee_leave_year_days WHERE request_id=? ORDER BY leave_year');
$crossDays->execute([$crossLeave]);
expect(array_map('intval',$crossDays->fetchAll(PDO::FETCH_COLUMN))===[$calendarYear,$nextYear],
    'cross-year requests split working days between the two calendar years');
$crossReport='/leave/review?employee=' . $crossYearEmployee;
$firstYearSettlement=$hr->request($crossReport . '&payment=paid&year=' . $calendarYear,200);
expect($firstYearSettlement->contains('/leave/view?id=' . $crossLeave . '"'),'first calendar year includes the designated settlement');
$secondYearSettlement=$hr->request($crossReport . '&payment=paid&year=' . $nextYear,200);
expect(!$secondYearSettlement->contains('/leave/view?id=' . $crossLeave . '"'),'the same payment is excluded from the second year');
$secondYearOperational=$hr->request($crossReport . '&year=' . $nextYear,200);
expect($secondYearOperational->contains('/leave/view?id=' . $crossLeave . '"') && !$secondYearOperational->contains('25,171.88'),
    'the second year retains the overlapping leave without repeating the first-year allowance');
echo 'LEAVE AUDIT ' . json_encode(['maternity_calendar_days'=>$maternity['calendar_days'],'maternity_working_days'=>$maternity['days'],
    'expected_after_overlap'=>(int)$combined['expected'],'deductions_after_overlap'=>(int)$combined['exempt_days'],
    'settled_amount'=>$paid['amount'],'settlement_year'=>$calendarYear,'current_hire_entitlement'=>20],JSON_THROW_ON_ERROR) . PHP_EOL;
echo "PASS: allowance register reporting, restricted settlement access and new-hire carry-forward\n";
echo "PASS: year rollover, legacy history, policy exceptions, maternity days, paid-once allowance and report-leave conflict\n";
