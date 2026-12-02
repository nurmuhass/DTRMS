<?php
declare(strict_types=1);

use Dtrms\Core\Database;
use Dtrms\Models\Notifications;
use Dtrms\Models\HrReviews;
use Dtrms\Models\StaffReports;
use Dtrms\Models\SupervisorReports;
use Dtrms\Services\SupervisorApproval;
use Dtrms\Services\HrApproval;

if (PHP_SAPI !== 'cli' || $argc !== 6 || !in_array($argv[4], ['supervisor', 'hr', 'absence'], true)
    || !in_array($argv[5], ['approved','returned'], true)
    || !str_starts_with(getenv('DB_NAME') ?: '', 'dtrms_test_')) {
    exit(2);
}
$config = require dirname(__DIR__) . '/bootstrap/app.php';
$db = Database::connect($config['database']);
$notifications = new Notifications($db);
$reviewer = $argv[4] === 'hr' ? new HrApproval($db, new HrReviews($db), $notifications)
    : new SupervisorApproval($db, new SupervisorReports($db), new StaffReports($db), $notifications);

echo "ready\n";
flush();
try {
    if ($argv[4] === 'absence') {
        $absences = new \Dtrms\Services\StaffAbsences($db);
        $monitor = new \Dtrms\Models\SubmissionMonitoring($db, new \Dtrms\Models\StaffWorkSchedules($db), '18:00');
        $absences->decide(['id' => (int) $argv[1]], $absences->find((int) $argv[2]), 'approve',
            'Concurrent review test', true, $monitor, new DateTimeImmutable());
    } else {
        $reviewer->decide((int) $argv[1], (int) $argv[2], $argv[3], $argv[5], 'Concurrent review test');
    }
    echo $argv[5] . "\n";
} catch (DomainException $error) {
    echo $error->getCode() . "\n";
}
