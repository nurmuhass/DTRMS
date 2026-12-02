<?php
declare(strict_types=1);

use Dtrms\Core\Database;
use Dtrms\Core\Migrator;

$config = require dirname(__DIR__) . '/bootstrap/app.php';
if (PHP_SAPI!=='cli' || !str_starts_with($config['database']['name'],'dtrms_test_')
    || $config['database']['host']!=='127.0.0.1') {
    throw new RuntimeException('Use an empty disposable loopback schema.');
}
$db = Database::connect($config['database']);
if ((int)$db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn()!==0) {
    throw new RuntimeException('The disposable upgrade schema must be empty.');
}
$directory = BASE_PATH . '/database/migrations';
$first = '20261202120001_create_employee_classification_verifications';
$second = '20261202120002_create_leave_opening_reconciliations';
$baseline = sys_get_temp_dir() . '/dtrms-classification-' . bin2hex(random_bytes(12));
if (!mkdir($baseline,0700)) {
    throw new RuntimeException('Could not create a disposable migration fixture directory.');
}
try {
    foreach (glob($directory . '/*.sql') as $file) {
        if (strcmp(basename($file,'.sql'),$first)<0 && !copy($file,$baseline . '/' . basename($file))) {
            throw new RuntimeException('Could not prepare the pre-upgrade migrations.');
        }
    }
    $old = (new Migrator($db,$baseline))->migrate();
} finally {
    foreach (glob($baseline . '/*.sql') as $file) {
        unlink($file);
    }
    rmdir($baseline);
}

$db->exec("INSERT INTO roles(code,name) VALUES ('staff','Staff') ON DUPLICATE KEY UPDATE id=roles.id");
$db->exec("INSERT INTO departments(code,name) VALUES ('CLASS-UPGRADE','Classification upgrade')");
$department = (int)$db->lastInsertId();
$db->exec("INSERT INTO users(role_id,department_id,staff_id,name,email,password_hash)
    SELECT id,$department,'UPGRADE-QA','Upgrade QA','upgrade@example.test','fixture-hash' FROM roles WHERE code='staff'");
$employee = (int)$db->lastInsertId();
$db->exec("INSERT INTO employee_leave_years(user_id,leave_year,opening_annual,opening_casual,finalized_at)
    VALUES ($employee,2025,10,5,CURRENT_TIMESTAMP)");
$db->exec("INSERT INTO employee_leave_requests(user_id,department_id,employee_name,stages,stage,type_code,start_date,
    end_date,working_days,consumes_balance,allowance,location,contact,reason,payment_status,payment_date,payment_reference)
    VALUES ($employee,$department,'Upgrade QA','[]','processed','annual','2025-06-05','2025-06-05',1,1,1,'QA','12345','QA',
    'paid','2025-06-05','EXISTING-QA')");
$request = (int)$db->lastInsertId();
$db->exec("INSERT INTO employee_leave_history(request_id,revision,request_version,actor_id,stage,action)
    VALUES ($request,1,1,$employee,'final','approve')");
$history = (int)$db->lastInsertId();
$db->exec("INSERT INTO employee_leave_year_transactions(history_id,user_id,leave_year,leave_type,reserved_delta,approved_delta)
    VALUES ($history,$employee,2025,'annual',-1,1)");
$db->exec("INSERT INTO employee_annual_allowances(user_id,leave_year,request_id,amount,status,payment_date,payment_reference)
    VALUES ($employee,2025,$request,14154.25,'paid','2025-06-05','EXISTING-QA')");
$tables = ['users','employee_leave_requests','employee_leave_history','employee_leave_years',
    'employee_leave_year_transactions','employee_annual_allowances'];
$snapshot = static function () use ($db,$tables): array {
    return array_map(static fn (string $table): array => $db->query('SELECT * FROM ' . $table)->fetchAll(),$tables);
};
$before = $snapshot();
$migrator = new Migrator($db,$directory);
$applied = $migrator->migrate();
if ($applied!==[$first,$second] || $migrator->migrate()!==[]) {
    throw new RuntimeException('Expected exactly two upgrade migrations and a clean subsequent run.');
}
foreach ($snapshot() as $index=>$rows) {
    if ($before[$index]!==$rows) {
        throw new RuntimeException('Upgrade changed ' . $tables[$index]);
    }
}
if ((int)$db->query('SELECT COUNT(*) FROM employee_classification_verifications')->fetchColumn()!==0) {
    throw new RuntimeException('Upgrade must not create implicit classifications.');
}
echo 'PASS: 9 upgrade assertions after ' . count($old) . " baseline migrations\n";
