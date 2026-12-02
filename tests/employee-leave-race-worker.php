<?php
declare(strict_types=1);

use Dtrms\Core\Database;
use Dtrms\Services\EmployeeLeave;
use Dtrms\Services\EmployeeLeaveCalendar;
use Dtrms\Services\LeaveAttachments;

if (PHP_SAPI!=='cli') {
    exit(1);
}
$config = require __DIR__ . '/../bootstrap/app.php';
if (!str_starts_with($config['database']['name'],'dtrms_test_') || $config['database']['host']!=='127.0.0.1') {
    exit(2);
}
$db = Database::connect($config['database']);
$leave = new EmployeeLeave($db,new LeaveAttachments($config['leave_storage']),new EmployeeLeaveCalendar($db));
$input = json_decode(stream_get_contents(STDIN),true,16,JSON_THROW_ON_ERROR);
try {
    $leave->submit(['id'=>(int)$argv[1]],$input,null);
    echo 'reserved';
} catch (DomainException $error) {
    echo str_contains($error->getMessage(),'days are available') ? 'balance blocked' : $error->getMessage();
}
