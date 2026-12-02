<?php
declare(strict_types=1);

use Dtrms\Core\Database;
use Dtrms\Services\LocalDemoData;

if (PHP_SAPI!=='cli') {
    http_response_code(404);
    exit;
}
$config = require dirname(__DIR__) . '/bootstrap/app.php';
if (!LocalDemoData::allowed($config)) {
    throw new RuntimeException('Use a dedicated local demo schema.');
}
$db = Database::connect($config['database']);
$checks = [
    '56 synthetic accounts' => "SELECT COUNT(*)=56 AND SUM(email NOT LIKE '%@example.test')=0 FROM users",
    'six departments with heads' => "SELECT COUNT(*)=6 AND SUM(hod_id IS NOT NULL)=6 FROM departments",
    'primary and backup for each department' => "SELECT COUNT(*)=12 AND SUM(assignment_role='primary')=6 FROM department_supervisors",
    'one intentionally unverified staff member per department' => "SELECT COUNT(*)=6 FROM users u JOIN roles r ON r.id=u.role_id
        WHERE r.code='staff' AND NOT EXISTS (SELECT 1 FROM employee_classification_verifications v WHERE v.user_id=u.id)",
    'position change history' => "SELECT EXISTS (SELECT 1 FROM employee_position_assignments GROUP BY user_id HAVING COUNT(*)>1)",
    'all eight leave workflow states' => "SELECT COUNT(DISTINCT stage)=8 FROM employee_leave_requests",
    'no self approval' => "SELECT COUNT(*)=0 FROM employee_leave_history h JOIN employee_leave_requests r ON r.id=h.request_id
        WHERE h.action<>'submit' AND h.actor_id=r.user_id",
    'cross-calendar-year reservations' => "SELECT EXISTS (SELECT 1 FROM employee_leave_year_days GROUP BY request_id HAVING COUNT(*)>1)",
    'split annual leave still has one allowance' => "SELECT EXISTS (SELECT 1 FROM employee_annual_allowances a
        WHERE a.status='paid' AND (SELECT COUNT(*) FROM employee_leave_requests r WHERE r.user_id=a.user_id AND r.type_code='annual'
        AND r.stage='processed')>1)",
    'approved absences per department' => "SELECT COUNT(*)=6 FROM staff_absence_requests WHERE status='approved'",
    'several weeks of flexible schedules' => 'SELECT COUNT(DISTINCT week_start)>=6 FROM staff_weekly_schedules',
    'early and backdated reports' => "SELECT COUNT(DISTINCT submission_timing)=2 FROM daily_reports
        WHERE submission_timing IN ('early','backdated')",
    'no outbound email queued' => 'SELECT COUNT(*)=0 FROM email_queue',
];
foreach ($checks as $label=>$sql) {
    if ((int)$db->query($sql)->fetchColumn()!==1) {
        throw new RuntimeException('Demo assertion failed: ' . $label);
    }
}
$origin = $argv[1] ?? '';
if ($origin==='') {
    echo 'PASS: ',count($checks)," demo dataset assertions\n";
    exit;
}
if (!preg_match('~\Ahttp://127\.0\.0\.1:[0-9]{1,5}\z~',$origin)) {
    throw new RuntimeException('Use the dedicated local demo URL.');
}
$password = rtrim((string)fgets(STDIN),"\r\n");
$logins = [
    'demo-ops-2@example.test'=>['/leave',200,'Annual allowance'],
    'demo-ops-7@example.test'=>['/leave',200,'Pending HR Classification'],
    'demo-ops-1@example.test'=>['/leave',200,'Leave Management'],
    'demo-backup-1@example.test'=>['/leave/review',200,'Leave'],
    'demo-hr-o1@example.test'=>['/leave/review',200,'Leave'],
    'demo-ic-1@example.test'=>['/leave/review',200,'Leave'],
    'demo-hr@example.test'=>['/hr-manager/positions',200,'Employee classification review'],
    'demo-admin@example.test'=>['/hr-manager/positions',403,'Access denied'],
];
foreach ($logins as $email=>[$path,$expected,$label]) {
    $h = curl_init($origin . '/login');
    curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIEFILE=>'',CURLOPT_TIMEOUT=>10]);
    if (!preg_match('/name="csrf" value="([a-f0-9]{64})"/',(string)curl_exec($h),$m)) {
        throw new RuntimeException('Could not load the demo login form.');
    }
    curl_setopt($h,CURLOPT_POSTFIELDS,http_build_query(['csrf'=>$m[1],'email'=>$email,'password'=>$password]));
    curl_exec($h);
    if (curl_getinfo($h,CURLINFO_HTTP_CODE)!==303) {
        throw new RuntimeException('Demo login did not redirect for ' . $email);
    }
    curl_setopt_array($h,[CURLOPT_URL=>$origin . $path,CURLOPT_HTTPGET=>true]);
    $page = (string)curl_exec($h);
    if (curl_getinfo($h,CURLINFO_HTTP_CODE)!==$expected || !str_contains($page,$label)) {
        throw new RuntimeException("Demo $path verification failed for $email.");
    }
    if ($email==='demo-hr@example.test') {
        $target = (int)$db->query("SELECT id FROM users WHERE staff_id='DEMO-OPS-2'")->fetchColumn();
        curl_setopt($h,CURLOPT_URL,$origin . '/hr-manager/positions/assign?id=' . $target);
        if (!str_contains((string)curl_exec($h),'Verify leave classification') || curl_getinfo($h,CURLINFO_HTTP_CODE)!==200) {
            throw new RuntimeException('Demo position assignment profile did not render.');
        }
    }
    if ($email==='demo-ops-7@example.test') {
        $date = (new DateTimeImmutable('next monday'))->format('Y-m-d');
        curl_setopt($h,CURLOPT_URL,$origin . '/leave/days?' . http_build_query(['type'=>'casual','start'=>$date,'end'=>$date]));
        if (!str_contains((string)curl_exec($h),'"days":1')
            || curl_getinfo($h,CURLINFO_HTTP_CODE)!==200) {
            throw new RuntimeException('Demo casual leave preview failed.');
        }
    }
}
echo 'PASS: ',count($checks),' dataset and ',(count($logins)+2)," authenticated demo route checks\n";
