<?php
declare(strict_types=1);

use Dtrms\Core\Database;
use Dtrms\Services\AnnualAllowanceRegister;
use Dtrms\Services\EmployeeLeave;
use Dtrms\Services\EmployeeLeaveCalendar;
use Dtrms\Services\LeaveAttachments;

$config = require dirname(__DIR__) . '/bootstrap/app.php';
if (PHP_SAPI!=='cli' || $config['database']['name']!=='dtrms_demo'
    || $config['database']['host']!=='127.0.0.1' || (int)$config['database']['port']!==33795) {
    throw new RuntimeException('This check requires the isolated office demo database.');
}
$db = Database::connect($config['database']);
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='dtrms_demo') {
    throw new RuntimeException('Unexpected database.');
}
$leave = new EmployeeLeave($db,new LeaveAttachments(sys_get_temp_dir()),new EmployeeLeaveCalendar($db));
$register = new AnnualAllowanceRegister($leave);
$actorId = (int)$db->query("SELECT id FROM users WHERE email='demo-hr@example.test'")->fetchColumn();
$actor = ['id'=>$actorId,'permissions'=>[EmployeeLeave::HR,EmployeeLeave::PAYMENT],'role_code'=>'hr_manager'];
$year = (int)($argv[1] ?? date('Y'));
$rows = $register->rows($year,0,0,'','unpaid');
$check = static function (bool $passes,string $label): void {
    if (!$passes) {
        throw new RuntimeException($label);
    }
    echo "PASS $label\n";
};
$check($actorId>0 && $rows!==[],'Demo fixture has an eligible unpaid allowance');
$row = $rows[0];
$fixture = $leave->find($row['id']);
$method = new ReflectionMethod($leave,'payment');
$today = date('Y-m-d');
foreach ([
    ['missing date',[], 'ref','', 'valid payment date'],
    ['future date',['payment_date'=>date('Y-m-d',time()+86400)],'ref','','valid payment date'],
    ['missing reference and remarks',['payment_date'=>$today],'','','reference or payment remarks'],
    ['reference only',['payment_date'=>$today],'QA reference','',null],
    ['remarks only',['payment_date'=>$today],'','QA remarks',null],
    ['reference and remarks',['payment_date'=>$today],'QA reference','QA remarks',null],
    ['Internal Control denied',['payment_date'=>$today],'QA reference','','unavailable'],
] as [$label,$input,$reference,$remarks,$expected]) {
    $db->beginTransaction();
    try {
        $reviewer = $actor;
        if ($label==='Internal Control denied') {
            $reviewer['permissions'][] = EmployeeLeave::CONTROL;
        }
        try {
            $method->invoke($leave,$fixture,$reviewer,'paid',$input+['payment_reference'=>$reference],$remarks);
            $check($expected===null,$label);
        } catch (DomainException $error) {
            $check($expected!==null && str_contains($error->getMessage(),$expected),$label);
        }
        $ledger = $leave->query('SELECT * FROM employee_annual_allowances WHERE request_id=?',[$row['id']])->fetch();
        if ($expected!==null) {
            $check($ledger['status']==='outstanding',"$label preserves unpaid status");
            continue;
        }
        $check($ledger['status']==='paid' && $ledger['payment_date']===$today && $ledger['payment_reference']===($reference ?: null)
            && $ledger['remarks']===($remarks ?: null) && $ledger['amount']===$row['amount'],"$label persists exact values");
        try {
            $method->invoke($leave,$fixture,$reviewer,'paid',['payment_date'=>$today,'payment_reference'=>'duplicate'],'');
            $check(false,'Duplicate payment rejected');
        } catch (DomainException $error) {
            $check($error->getCode()===409,'Duplicate payment rejected');
        }
    } finally {
        $db->rollBack();
    }
}
$paid = $register->rows($year,0,0,'','paid');
$split = array_values(array_filter($paid,static fn(array $record): bool => $record['count']>1));
$check($split!==[],'Split applications share a single paid row');
$check(count($split[0]['applications'])===$split[0]['count'],'Supporting application links are retained');
$combined = $register->rows($year,0,0,'','combined');
$check(count($combined)===count($paid)+count($rows)
    && count(array_unique(array_column($combined,'staff_id')))===count($combined),
    'Combined register contains only paid and eligible unpaid employees, once each');
$db->beginTransaction();
try {
    $leave->query("UPDATE employee_leave_requests SET allowance_year=?,start_date='1000-01-01' WHERE id=?",[$year,$row['id']]);
    $unverified = array_column($register->rows($year,0,0,'','ineligible'),null,'id')[$row['id']] ?? null;
    $check($unverified && $unverified['amount']===null && str_contains($unverified['reason'],'Pending HR Classification'),
        'An unverified application shows a reason without an allowance');
} finally {
    $db->rollBack();
}
$db->beginTransaction();
try {
    foreach (array_slice($split[0]['applications'],0,2) as $index=>$id) {
        $leave->query('UPDATE employee_leave_requests SET location=? WHERE id=?',[$index===0?'HQ':'State',$id]);
    }
    $filtered = $register->rows($year,0,0,'State','paid');
    $located = array_column($filtered,null,'id')[$split[0]['id']] ?? null;
    $check($located && str_contains($located['location'],'HQ') && str_contains($located['location'],'State'),
        'A location filter retains both historical locations in the combined entry');
} finally {
    $db->rollBack();
}
$check(AnnualAllowanceRegister::totals([
    ['amount'=>'77212.50','status'=>'paid'],['amount'=>'61781.25','status'=>'unpaid'],['amount'=>null,'status'=>'ineligible'],
])===['Employees'=>3,'Approved allowance'=>'138993.75','Paid amount'=>'77212.50','Outstanding amount'=>'61781.25'],
    'Financial totals use exact cents and exclude ineligible amounts');
