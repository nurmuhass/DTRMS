<?php
declare(strict_types=1);

use Dtrms\Core\Database;
use Dtrms\Models\EmployeePositions;
use Dtrms\Services\EmployeeLeave;
use Dtrms\Services\EmployeeLeaveCalendar;
use Dtrms\Services\LeaveAttachments;

$config = require dirname(__DIR__) . '/bootstrap/app.php';
if (PHP_SAPI!=='cli' || !str_starts_with($config['database']['name'],'dtrms_test_')
    || $config['database']['host']!=='127.0.0.1') {
    throw new RuntimeException('Use a freshly migrated and seeded disposable loopback schema.');
}
$db = Database::connect($config['database']);
$assertions = 0;
function check(bool $condition,string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $GLOBALS['assertions']++;
}
function denied(callable $action,int $code): void {
    try {
        $action();
    } catch (DomainException $error) {
        check($error->getCode()===$code,$error->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection.');
}

$catalog = new EmployeePositions($db);
$calendar = new EmployeeLeaveCalendar($db);
$leave = new EmployeeLeave($db,new LeaveAttachments(''),$calendar);
if (($argv[1] ?? '')==='pay-worker') {
    $startAt = (float)$argv[5];
    while (microtime(true)<$startAt) {
        usleep(1000);
    }
    try {
        $leave->decide((int)$argv[2],['id'=>(int)$argv[3],'permissions'=>['employee_leave_payment']],[
            'decision'=>'paid','version'=>$argv[4],'payment_date'=>date('Y-m-d'),'payment_reference'=>'QA-CONCURRENT',
        ]);
        exit(0);
    } catch (DomainException $error) {
        exit($error->getCode()===409 ? 9 : 1);
    }
}
$today = date('Y-m-d');
$year = (int)substr($today,0,4);
$tomorrow = (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
$nextYear = ($year+1) . '-01-02';
$db->exec("INSERT INTO departments(code,name) VALUES ('CLASS-QA','Classification QA')");
$department = (int)$db->lastInsertId();
$create = $db->prepare('INSERT INTO users(role_id,department_id,staff_id,name,email,password_hash,created_at)
    SELECT id,?,?,?,?,?,? FROM roles WHERE code=?');
$add = static function (string $name,string $role='staff') use ($db,$create,$department,$today): int {
    $create->execute([$department,$name,$name,$name . '@example.test','test-only-hash',"$today 08:00:00",$role]);
    return (int)$db->lastInsertId();
};
$hr = ['id'=>$add('QA-HR','hr_manager'),'role_code'=>'hr_manager','permissions'=>['hr_manage_organization','employee_leave_payment']];
$control = ['id'=>$add('QA-CONTROL','internal_control'),'role_code'=>'internal_control','permissions'=>['employee_leave_control']];
$junior = $add('QA-JUNIOR');
$intermediate = $add('QA-INTERMEDIATE');
$senior = $add('QA-SENIOR');
$held = $add('QA-HELD');
$terms = static fn (string $grade,int $days,string $date): array => [
    'grade'=>$grade,'annual_days'=>(string)$days,'allowance_amount'=>'123.45','effective_from'=>$date,'reason'=>'Verified QA evidence',
];
$balance = static fn (int $id,string $date,string $type='annual'): array => $calendar->balanceAt($id,'junior',$type,(int)substr($date,0,4),$date);

check($catalog->verification($junior,$today)===null,'Default Junior is unverified.');
check($balance($junior,$today)['entitlement']===null,'Default Junior does not receive annual days.');
check($balance($junior,$today,'casual')['entitlement']===5,'Unverified employee retains casual entitlement.');
denied(fn () => $leave->preview($junior,$today,$today,'annual'),409);
denied(fn () => $leave->submit(['id'=>$junior],[
    'type'=>'annual','start_date'=>$today,'end_date'=>$today,'location'=>'QA','contact'=>'12345','reason'=>'QA','confirmed'=>'1',
],null),409);
$calendar->openYear($junior,'junior',$year);
check((int)$db->query("SELECT COUNT(*) FROM employee_leave_years WHERE user_id=$junior AND opening_annual IS NULL AND finalized_at IS NULL")->fetchColumn()===1,'An unresolved opening can support an independent casual ledger without finalizing annual terms.');
denied(fn () => $catalog->verify($control,$junior,$terms('junior',10,$today)),403);

$catalog->verify($hr,$junior,$terms('junior',10,$today));
$catalog->verify($hr,$intermediate,$terms('intermediate',15,$today));
$catalog->verify($hr,$senior,$terms('senior',20,$today));
foreach ([$junior=>10,$intermediate=>15,$senior=>20] as $id=>$days) {
    check($balance($id,$today)['entitlement']===$days,'Verified annual terms are used.');
}
$calendar->initializeYear($year,100);
$calendar->initializeYear($year,100);
check((int)$db->query("SELECT COUNT(*) FROM employee_leave_years WHERE user_id=$junior AND leave_year=$year AND finalized_at IS NOT NULL")->fetchColumn()===1,
    'Verified recent employee opens exactly once.');
check((int)$db->query("SELECT COUNT(*) FROM employee_leave_years WHERE user_id=$held")->fetchColumn()===0,'Worker skips unresolved employee.');

$catalog->verify($hr,$junior,$terms('intermediate',15,$tomorrow));
check($balance($junior,$today)['entitlement']===10,'Future grade does not alter today.');
check($balance($junior,$nextYear)['entitlement']===15,'Updated grade applies next year.');
check(count($catalog->verifications($junior))===2,'Prior verification is retained.');
check((int)$db->query("SELECT opening_annual FROM employee_leave_years WHERE user_id=$junior AND leave_year=$year")->fetchColumn()===10,
    'Finalized opening remains intact.');

$filtered = $catalog->staff($today,0,1,false,'QA-JUNIOR',$department,'title');
check(count($filtered)===1 && (int)$filtered[0]['id']===$junior && $filtered[0]['position_id']===null
    && (bool)$filtered[0]['verified'],'Department and search find verified grade-only employee with missing title.');

$outdatedGradeDate = (new DateTimeImmutable($tomorrow))->modify('+1 day')->format('Y-m-d');
$catalog->verify($hr,$senior,$terms('intermediate',15,$outdatedGradeDate));
$current = $catalog->positions($tomorrow)[0];
$catalog->assign($hr,$senior,(int)$current['position_id'],['effective_from'=>$tomorrow,'reason'=>'QA promotion']);
check($balance($senior,$today)['entitlement']===20,'Future managed assignment leaves earlier verification intact.');
check($catalog->verification($senior,$tomorrow)!==null,'HR assignment automatically verifies the effective position.');
check($balance($senior,$tomorrow)['entitlement']===(int)$current['annual_days'],'Managed verified terms override form values.');
$inactivate = (new DateTimeImmutable($tomorrow))->modify('+1 day')->format('Y-m-d');
check($catalog->verification($senior,$outdatedGradeDate)['name']===$current['name'],
    'A superseded grade-only verification cannot mask a later managed appointment.');
$catalog->save($hr,(int)$current['position_id'],['name'=>$current['name'],'grade'=>$current['grade'],'days'=>(string)$current['annual_days'],
    'amount'=>$current['allowance_amount'],'active'=>'0','effective_from'=>$inactivate,'reason'=>'QA inactive']);
check($balance($senior,$inactivate)['entitlement']===null,'Inactive position cannot provide new annual terms.');

$insert = $db->prepare("INSERT INTO employee_leave_requests
    (user_id,department_id,employee_name,stages,stage,type_code,start_date,end_date,working_days,consumes_balance,allowance,location,contact,reason,payment_status)
    VALUES (?,?,?,'[]','processed','annual',?,?,1,1,1,'QA','12345','QA',?)");
$insert->execute([$held,$department,'QA-HELD',$today,$today,'outstanding']);
$request = (int)$db->lastInsertId();
$db->exec("INSERT INTO employee_annual_allowances(user_id,leave_year,request_id,status) VALUES ($held,$year,$request,'outstanding')");
$adjust = ['decision'=>'adjust','version'=>'1','amount'=>'123.45','comments'=>'QA historical reconciliation'];
denied(fn () => $leave->decide($request,$hr,$adjust),409);
denied(fn () => $leave->decide($request,$control,$adjust),403);
check($db->query("SELECT amount FROM employee_annual_allowances WHERE request_id=$request")->fetchColumn()===null,
    'Blocked adjustments leave amount unset.');
$catalog->verify($hr,$held,$terms('junior',10,$tomorrow));
denied(fn () => $leave->decide($request,$hr,$adjust),409);
$catalog->verify($hr,$held,$terms('junior',10,$today));
denied(fn () => $leave->decide($request,$hr,array_replace($adjust,['amount'=>'1.00'])),409);
$leave->decide($request,$hr,$adjust);
$paid = ['decision'=>'paid','version'=>'2','payment_date'=>$today,'payment_reference'=>'QA-PAID'];
$leave->decide($request,$hr,$paid);
denied(fn () => $leave->decide($request,$hr,array_replace($paid,['version'=>'3'])),409);
$record = $db->query("SELECT * FROM employee_annual_allowances WHERE request_id=$request")->fetch();
$catalog->verify($hr,$held,$terms('senior',20,$nextYear));
check($db->query("SELECT * FROM employee_annual_allowances WHERE request_id=$request")->fetch()===$record,
    'Later classification leaves payment untouched.');
check($record['amount']==='123.45' && $record['payment_reference']==='QA-PAID','Verified payment retains exact amount and reference.');
$catalog->verify($hr,$junior,$terms('senior',20,$today));
$catalog->reconcileOpening($hr,$junior,['leave_year'=>(string)$year,'reason'=>'QA reconciles the opening evidence']);
$reconciliation = $catalog->openingReconciliations($junior)[0];
check((int)$reconciliation['original_annual']===10 && (int)$reconciliation['reconciled_annual']===20,
    'Reconciliation records both values without rewriting the opening.');
check((int)$db->query("SELECT opening_annual FROM employee_leave_years WHERE user_id=$junior AND leave_year=$year")->fetchColumn()===10,
    'Original opening remains intact after reconciliation.');
denied(fn () => $catalog->reconcileOpening($control,$junior,['leave_year'=>(string)$year,'reason'=>'QA']),403);

$priorYear = $year-1;
$prior = "$priorYear-01-03";
$insert->execute([$intermediate,$department,'QA-INTERMEDIATE',$prior,$prior,'paid']);
$legacy = (int)$db->lastInsertId();
$db->exec("INSERT INTO employee_annual_allowances(user_id,leave_year,request_id,amount,status,payment_date,payment_reference)
    VALUES ($intermediate,$priorYear,$legacy,23.45,'paid','$prior','QA-LEGACY')");
$original = $leave->find($legacy);
check($original !== null && $db->query("SELECT amount FROM employee_annual_allowances WHERE request_id=$legacy")->fetchColumn()==='23.45',
    'Unverified historical payment remains readable.');
$catalog->verify($hr,$intermediate,$terms('intermediate',15,$prior));
check($leave->find($legacy)===$original,'Historical verification leaves existing paid request unchanged.');

$insert->execute([$senior,$department,'QA-SENIOR',$today,$today,'outstanding']);
$race = (int)$db->lastInsertId();
$db->exec("INSERT INTO employee_annual_allowances(user_id,leave_year,request_id,amount,status)
    VALUES ($senior,$year,$race,123.45,'outstanding')");
$leave->decide($race,$hr,$adjust);
$workers = [];
$startAt = (string)(microtime(true)+0.8);
for ($i=0;$i<2;$i++) {
    $process = proc_open([PHP_BINARY,__FILE__,'pay-worker',(string)$race,(string)$hr['id'],'2',$startAt],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the concurrent payment test.');
    }
    $workers[] = [$process,$pipes];
}
$codes = [];
foreach ($workers as [$process,$pipes]) {
    foreach ($pipes as $pipe) {
        fclose($pipe);
    }
    $codes[] = proc_close($process);
}
sort($codes);
check($codes===[0,9],'Exactly one concurrent payment succeeds.');
check((int)$db->query("SELECT COUNT(*) FROM employee_annual_allowances WHERE user_id=$senior AND leave_year=$year AND status='paid'")->fetchColumn()===1,
    'Concurrent attempts retain one paid register row.');

echo "PASS: $assertions employee classification assertions\n";
