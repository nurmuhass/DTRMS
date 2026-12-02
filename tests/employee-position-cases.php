<?php
declare(strict_types=1);

use Dtrms\Models\EmployeePositions;
use Dtrms\Services\EmployeeLeaveCalendar;

$positions = new EmployeePositions($db);
$currentPositionDate = date('Y-m-d');
$catalog = array_column($positions->positions($currentPositionDate),null,'name');
$expectedPositions = [
    'Senior Manager'=>['senior',20,'154212.50'], 'Manager'=>['senior',20,'77212.50'],
    'Deputy Manager'=>['senior',20,'66806.38'], 'Assistant Manager'=>['intermediate',15,'61781.25'],
    'Principal Officer'=>['intermediate',15,'52421.88'], 'Senior Officer'=>['intermediate',15,'47343.75'],
    'Officer I'=>['intermediate',15,'31500.00'], 'Officer II'=>['intermediate',15,'25171.88'],
    'Principal Clerk'=>['junior',10,'18890.63'], 'Office Clerk'=>['junior',10,'14154.25'], 'Office Assistant'=>['junior',10,'14154.25'],
];
expect(count($catalog)===11,'migration seeds all 11 supplied positions');
foreach ($expectedPositions as $name=>$expected) {
    $actual = $catalog[$name] ?? [];
    expect([$actual['grade'] ?? null,(int)($actual['annual_days'] ?? 0),$actual['allowance_amount'] ?? null]===$expected,
        "$name matches the supplied category, working days and decimal allowance");
}
expect((int)$db->query('SELECT COUNT(*) FROM employee_position_assignments')->fetchColumn()===0,
    'catalog seeding does not infer assignments for pre-existing accounts');
$positionDashboard = '/hr-manager/positions';
$hr->request($positionDashboard,200);
expect($hr->contains('Position and Leave Policy Management') && $hr->contains('₦154,212.50'),'HR sees the position catalog with naira values');
$adminBrowser->request($positionDashboard,403);
$officerBrowser->request($positionDashboard,403);
$emp->request($positionDashboard,403);
$positionForm = $positionDashboard . '/edit';
$positionToken = $hr->request($positionForm,200)->csrf();
$example = ['csrf'=>$positionToken,'name'=>'Facilities Specialist','grade'=>'junior','days'=>'10','amount'=>'20000.55',
    'active'=>'1','effective_from'=>$currentPositionDate,'reason'=>'Authorized new position'];
$hr->request($positionForm,403,array_replace($example,['csrf'=>'invalid']));
$hr->request($positionForm,422,array_replace($example,['amount'=>'20000.555']));
$hr->request($positionForm,422,array_replace($example,['effective_from'=>'2000-01-01']));
$hr->request($positionForm,303,$example);
$createdPosition = array_column($positions->positions($currentPositionDate),null,'name')['Facilities Specialist'];
expect($createdPosition['allowance_amount']==='20000.55','HR creates a position with exact decimal pay terms');
$managedId = (int)$createdPosition['id'];
$inactiveDate = (new DateTimeImmutable('+2 days'))->format('Y-m-d');
$hr->request($positionForm . '?id=' . $managedId,303,array_replace($example,[
    'name'=>'Facilities Coordinator','grade'=>'intermediate','days'=>'15','amount'=>'25000.01','active'=>'0',
    'effective_from'=>$inactiveDate,'reason'=>'Restructuring effective next week',
]));
expect($positions->position($managedId,$currentPositionDate)['is_active']
    && !$positions->position($managedId,$inactiveDate)['is_active'],'deactivation and edited terms take effect on their selected date');
expect($hr->request($positionForm . '?id=' . $managedId,200)->contains('Facilities Specialist')
    && $hr->contains('Facilities Coordinator'),'position revision screen preserves earlier terms');

$provisionLeaveUser->execute([$leaveDept,'POS-EMPLOYEE','Position Fixture','position-employee@example.test',$leaveHash,'junior','staff']);
$employeePositionId = (int)$db->lastInsertId();
$positionEmployee = new TestBrowser($argv[1]);
$loginWith($positionEmployee,'position-employee@example.test',$leavePassword,303,'/');
$positionSupervisor = '/hr-manager/staff/supervisor?id=' . $employeePositionId;
$hr->request($positionSupervisor,303,['csrf'=>$hr->request($positionSupervisor,200)->csrf(),
    'supervisor_id'=>$leaveUsers['leader'],'reason'=>'Position workflow test reporting line']);
$positionAssign = $positionDashboard . '/assign?id=' . $employeePositionId;
$positionAssignToken = $hr->request($positionAssign,200)->csrf();
$hr->request($positionAssign,422,['csrf'=>$positionAssignToken,'position'=>$managedId,
    'effective_from'=>$inactiveDate,'reason'=>'Inactive position must be rejected']);
$priorAnnual = $getLeave($annual);
$officerPosition = (int)$catalog['Officer I']['id'];
$hr->request($positionAssign,303,['csrf'=>$positionAssignToken,'position'=>$officerPosition,
    'effective_from'=>$currentPositionDate,'reason'=>'Confirmed appointment as Officer I']);
expect($hr->request($positionAssign,200)->contains('₦31,500.00') && $hr->contains('15 working days')
    && $hr->contains('5 working days') && $hr->contains('Head Leave QA') && $hr->contains('Leader Leave QA'),
    'HR profile combines managed position, HOD, supervisor, annual allowance and casual entitlement');
expect($hr->request('/hr-manager/staff/edit?id=' . $employeePositionId,200)->contains('Officer I'),
    'the normal HR account profile shows the managed position');
expect($hr->request($positionDashboard . '?position=' . $officerPosition,200)->contains('Position Fixture'),
    'HR can group staff by position');

$snapshotId = $postLeave($positionEmployee,$leaveInput('annual',140,142));
$snapshot = $getLeave($snapshotId);
$openingTerms = json_decode($snapshot['position_snapshot'],true,16,JSON_THROW_ON_ERROR);
expect($snapshot['employee_position']==='Officer I' && $snapshot['allowance_amount']==='31500.00'
    && (int)$snapshot['working_days']===3 && (int)$openingTerms['annual_days']===15,
    'a multi-day annual application snapshots the whole position allowance and separate day entitlement');
$actionLeave($leader,$snapshotId,'approve');
$actionLeave($head,$snapshotId,'approve');
$actionLeave($hr,$snapshotId,'approve');
$actionLeave($control,$snapshotId,'approve');
$actionLeave($hr,$snapshotId,'approve');
$actionLeave($hr,$snapshotId,'outstanding');
$oldPaymentState = $getLeave($snapshotId);
expect($oldPaymentState['payment_status']==='outstanding'
    && $positionEmployee->request('/leave/view?id=' . $snapshotId,200)->contains('₦31,500.00'),
    'finalized annual allowance is visible and remains outstanding until a verified payment is recorded');

$revisedOn = $leaveDate(147);
$manageOfficer = $positionForm . '?id=' . $officerPosition;
$hr->request($manageOfficer,303,['csrf'=>$hr->request($manageOfficer,200)->csrf(),'name'=>'Officer I','grade'=>'intermediate',
    'days'=>'16','amount'=>'32000.05','active'=>'1','effective_from'=>$revisedOn,'reason'=>'Effective-dated position allowance revision']);
$promotedOn = $leaveDate(154);
$hr->request($positionAssign,303,['csrf'=>$positionAssignToken,'position'=>(int)$catalog['Manager']['id'],
    'effective_from'=>$promotedOn,'reason'=>'Confirmed promotion to Manager']);
$positionHistory = $positions->history($employeePositionId);
expect(count($positionHistory)===2 && $positionHistory[0]['name']==='Manager' && $positionHistory[1]['name']==='Officer I'
    && (int)$positionHistory[0]['changed_by']===$managerId && $positionHistory[0]['reason']==='Confirmed promotion to Manager',
    'assignment changes retain both appointments, effective dates, manager and reason');
expect($positions->forEmployee($employeePositionId,$leaveDate(140))['allowance_amount']==='31500.00'
    && $positions->forEmployee($employeePositionId,$revisedOn)['allowance_amount']==='32000.05'
    && $positions->forEmployee($employeePositionId,$promotedOn)['allowance_amount']==='77212.50',
    'amounts follow the effective position and position revision');
$leaveTermCalendar = new EmployeeLeaveCalendar($db);
$year = (int)$baseLeaveDay->format('Y');
$previousBalance = $leaveTermCalendar->balanceAt($employeePositionId,'junior','annual',$year,$leaveDate(140));
$raisedBalance = $leaveTermCalendar->balanceAt($employeePositionId,'junior','annual',$year,$promotedOn);
expect($previousBalance['entitlement']===15 && $raisedBalance['entitlement']===20
    && $previousBalance['taken']===3 && $raisedBalance['taken']===3 && $raisedBalance['remaining']===17,
    'promotion changes the effective cap and carries existing annual days taken forward');
expect($getLeave($snapshotId)===$oldPaymentState && $getLeave($annual)===$priorAnnual,
    'position revisions and reassignment leave approved applications and recorded allowance state intact');
$promotedLeave = $postLeave($positionEmployee,$leaveInput('annual',154,154));
expect($getLeave($promotedLeave)['allowance_amount']==='77212.50'
    && $getLeave($promotedLeave)['employee_position']==='Manager','applications starting on the promotion date use the new allowance');
$nonAnnualPositionLeave = $postLeave($positionEmployee,$leaveInput('sick',161,161),422);
expect($nonAnnualPositionLeave===null && $positionEmployee->contains('Attach the supporting document'),'existing leave policy still applies to positioned employees');

$leavePolicyToken = $hr->request('/leave/policies',200)->csrf();
$policyDate = $year . '-07-01';
$hr->request('/leave/policies',303,['csrf'=>$leavePolicyToken,'code'=>'casual','senior_days'=>'6','intermediate_days'=>'6','junior_days'=>'6',
    'effective_from'=>$policyDate,'internal_review'=>'1','consumes_balance'=>'1','eligible_grades'=>['senior','intermediate','junior']]);
$hr->request('/leave/policies',303,['csrf'=>$leavePolicyToken,'code'=>'maternity','max_months'=>'3',
    'effective_from'=>$policyDate,'internal_review'=>'1','eligible_grades'=>['senior','intermediate','junior']]);
expect((int)$leaveTermCalendar->policy('casual',($year-1) . '-12-31')['senior_days']===5
    && (int)$leaveTermCalendar->policy('casual',$policyDate)['senior_days']===6
    && (int)$leaveTermCalendar->policy('maternity',($year-1) . '-12-31')['max_months']===2
    && (int)$leaveTermCalendar->policy('maternity',$policyDate)['max_months']===3,
    'casual and maternity policies keep historical values until their effective dates');
expect($hr->request('/leave/policies?as_of=' . $policyDate,200)->contains('Leave policy history'),'policy changes are visible in history');
expect((int)$db->query("SELECT COUNT(*) FROM audit_logs WHERE event IN ('employee_position_assigned','employee_position_version_created')
    AND actor_id=$managerId")->fetchColumn()>=5,'position and assignment changes are audited');
$positionLookup = '/hr-manager/staff/position-options?effective_from=' . $revisedOn;
expect($hr->request($positionLookup,200,json:true)->contains('32000.05') || $hr->contains('32,000.05'),
    'Position selector resolves future catalogue terms as of the assignment date');
$officerBrowser->request($positionLookup,403,json:true);
$positionCreation = '/hr-manager/staff/edit';
$positionSetup = $hr->request($positionCreation,200);
expect($positionSetup->contains('name="position_id"') && $positionSetup->contains('Senior Officer'), 'Create account lists managed PHML positions');
$appointedFields = ['csrf'=>$positionSetup->csrf(),'position_id'=>(int)$catalog['Senior Officer']['id'],
    'position_effective_from'=>$currentPositionDate,'staff_id'=>'POS-NEW-HIRE','name'=>'New Managed Hire',
    'email'=>'new-managed-hire@example.test','role'=>'staff','department_id'=>$leaveDept];
$hr->request($positionCreation,422,array_replace($appointedFields,['position_id'=>999999]));
expect($userId('POS-NEW-HIRE')===0,'Invalid position rolls account creation back');
$hr->request($positionCreation,200,$appointedFields);
$newHire = $userId('POS-NEW-HIRE');
$newHireTerms = $positions->verification($newHire,$currentPositionDate);
expect($newHireTerms['name']==='Senior Officer' && $newHireTerms['grade']==='intermediate'
    && (int)$newHireTerms['annual_days']===15 && $newHireTerms['allowance_amount']==='47343.75',
    'Creating an employee with a managed position derives verified effective terms');
$hr->request($positionCreation,422,array_replace($appointedFields,['role'=>'hr_officer','staff_id'=>'POS-OFFICE','email'=>'pos-office@example.test']));
expect($userId('POS-OFFICE')===0,'Office account creation cannot assign a personal leave position');
echo "PASS: exact position seeds, HR position management, effective-dated history and policy, allowance snapshots, and historical balance preservation\n";
