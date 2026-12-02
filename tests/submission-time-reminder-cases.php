<?php
declare(strict_types=1);

// Loaded by authentication.php against the disposable integration database.
use Dtrms\Models\EmailQueue;
use Dtrms\Models\Notifications;
use Dtrms\Models\StaffReports;
use Dtrms\Models\WeeklySchedules;
use Dtrms\Services\DailyReporting;
use Dtrms\Services\OperationalPolicy;
use Dtrms\Services\WeeklyCompliance;
use Dtrms\Services\WeeklyReminders;

$lagos = new DateTimeZone('Africa/Lagos');
$day = (new DateTimeImmutable('today', $lagos))->modify('+15 days');
$reportModel = new StaffReports($db);
$timeReports = new DailyReporting($db, $reportModel);
$fields = array_replace($complete, ['report_date' => $day->format('Y-m-d'), 'additional_information' => '', 'work_end_time' => '99:99']);
$expectError = static function (callable $action, string $message): void {
    try {
        $action();
        expect(false, $message);
    } catch (DomainException $error) {
        expect(str_contains($error->getMessage(), $message), "Validation message: $message");
    }
};

$opened = WeeklyCompliance::utc($day->setTime(8, 15));
$expectError(static fn () => $timeReports->save($owner, null, $fields, true, $day->setTime(16, 59), $opened), DailyReporting::EARLY_WARNING);
$earlyId = $timeReports->save($owner, null, array_replace($fields, ['additional_information' => 'Early close for a scheduled appointment.']),
    true, $day->setTime(16, 59), $opened);
$early = $reportModel->find($owner, $earlyId);
expect($early['submission_timing'] === 'early' && $early['work_end_time'] === '16:59:00'
    && $early['work_ended_at'] === $early['submitted_at'] && $early['entry_opened_at'] === $opened
    && (int) $early['working_minutes'] === 524, 'early Lagos submission ignores the manual end and calculates 524 minutes');
expect($portal->request("$show?id=$earlyId", 200)->contains('Submitted early')
    && $portal->contains('Early close for a scheduled appointment.'), 'staff detail renders timing and explanation');
$earlySupervisorPath = "/supervisor/report?id=$earlyId";
$earlyReview = $anotherReviewer->request($earlySupervisorPath, 200);
expect($earlyReview->contains('Submitted early') && $earlyReview->contains('Early close for a scheduled appointment.')
    && $earlyReview->contains('8 h 44 min'), 'supervisor sees the exact recorded duration, timing classification and explanation');
$anotherReviewer->request($earlySupervisorPath, 303, [
    'csrf' => $earlyReview->csrf(), 'lock_version' => '1', 'decision' => 'approved', 'comments' => 'Reviewed the recorded times.',
]);
$earlyHr = $hr->request("/hr/reports/view?id=$earlyId", 200);
expect($earlyHr->contains('Submitted early') && $earlyHr->contains('Early close for a scheduled appointment.')
    && $earlyHr->contains('8 h 44 min'), 'HR sees the same timing and explanation after supervisor approval');
if (class_exists(\PhpOffice\PhpSpreadsheet\Reader\Xlsx::class) && class_exists(\Dompdf\Dompdf::class)) {
    $earlyWorkbook = $loadWorkbook($hr->request("/reports/export?id=$earlyId&format=xlsx", 200)->body());
    $earlyFacts = array_column(array_slice($earlyWorkbook->getSheet(0)->toArray(), 4), 1, 0);
    expect($earlyFacts['Submission timing'] === 'Submitted early' && $earlyFacts['Recorded work duration'] === '8 h 44 min'
        && $earlyFacts['Additional information'] === 'Early close for a scheduled appointment.', 'Excel includes timing, duration and explanation');
    $earlyWorkbook->disconnectWorksheets();
    expect(str_starts_with($hr->request("/reports/export?id=$earlyId&format=pdf", 200)->body(), '%PDF-'),
        'HR can generate the PDF for the same early submission');
}

$next = $day->modify('+1 day');
$nextFields = array_replace($fields, ['report_date' => $next->format('Y-m-d'), 'work_end_time' => '']);
$nextOpened = WeeklyCompliance::utc($next->setTime(8, 30));
$expectError(static fn () => $timeReports->save($owner, null, $nextFields, true, $day->setTime(17, 5), $opened), 'authorized date limit');
$expectError(static fn () => $timeReports->save($owner, null, $nextFields, true, $next->setTime(17, 5),
    WeeklyCompliance::utc($next->setTime(17, 6))), 'at or before the recorded end');
$expectError(static fn () => $timeReports->save($owner, null, $nextFields, true, $next->setTime(17, 5),
    '2026-02-30 08:00:00'), 'system-recorded time is invalid');
$normalId = $timeReports->save($owner, null, $nextFields, true, $next->setTime(17, 5), $nextOpened);
$normal = $reportModel->find($owner, $normalId);
expect($normal['submission_timing'] === 'normal' && $normal['additional_information'] === null
    && $normal['work_end_time'] === '17:05:00' && (int) $normal['working_minutes'] === 515, 'after 17:00 accepts no explanation and records 515 minutes');
expect(DailyReporting::duration(null, $normal['work_ended_at'], $normal['report_date']) === null, 'missing historical start has unavailable duration');
expect(DailyReporting::duration(WeeklyCompliance::utc($day->setTime(22, 0)), $normal['work_ended_at'],
    $normal['report_date']) === null, 'a cross-midnight opening does not invent an overnight shift');

$previous = $day->modify('-1 day');
$priorFields = array_replace($fields, ['report_date' => $previous->format('Y-m-d'), 'work_end_time' => '16:20']);
$expectError(static fn () => $timeReports->save($owner, null, $priorFields, true, $day->setTime(17, 0), $opened), DailyReporting::BACKDATED_WARNING);
$expectError(static fn () => $timeReports->save($owner, null, array_replace($priorFields, ['work_end_time' => '',
    'additional_information' => 'Network outage.']), true, $day->setTime(17, 0), $opened), 'valid Time ended');
$lateId = $timeReports->save($owner, null, array_replace($priorFields, ['additional_information' => 'Network outage.']),
    true, $day->setTime(17, 0), $opened);
$late = $reportModel->find($owner, $lateId);
expect($late['submission_timing'] === 'backdated' && $late['work_end_time'] === '16:20:00' && $late['work_ended_at'] === null
    && $late['working_minutes'] === null && $late['submitted_at'] === WeeklyCompliance::utc($day->setTime(17, 0)), 'backdated report retains manual end and actual submission, without invented duration');

$historicalStart = WeeklyCompliance::utc($previous->setTime(8, 0));
expect(DailyReporting::historicalDuration($historicalStart, '16:20:00', $previous->format('Y-m-d')) === 500,
    'a historical end can be compared with a same-date recorded opening');
$expectError(static fn () => DailyReporting::historicalDuration($historicalStart, '07:59:00', $previous->format('Y-m-d')),
    'at or before the recorded end');

$week = WeeklyCompliance::week($day)->modify('+28 days');
$weekKey = $week->format('Y-m-d');
$friday = $week->modify('-3 days')->setTime(17, 30);
$saturday = $friday->modify('+1 day');
$sunday = $friday->modify('+2 days');
$weeklyPolicy = array_replace(OperationalPolicy::DEFAULTS, ['reminders_enabled' => true, 'reminder_time' => '17:00']);
$oldReminderMailSettings = $storedSettings->configuration();
$reminderMailSettings = array_replace($oldReminderMailSettings, [
    'email_enabled' => true, 'smtp_host' => 'mail.example.test', 'email_from' => 'logbook@example.test',
]);
$storedSettings->update($adminId, $reminderMailSettings, $storedSettings::version($oldReminderMailSettings));
$weeklyWorker = new WeeklyReminders($db, new Notifications($db));
$weekModel = new WeeklySchedules($db);
$days = [$weekKey, $week->modify('+2 days')->format('Y-m-d'), $week->modify('+4 days')->format('Y-m-d')];
$weekModel->change($owner, $owner, $week, $days, 'draft', '', false, $friday);
$eventCount = $db->prepare("SELECT COUNT(*) FROM notification_events WHERE user_id=? AND type='weekly_schedule_missing' AND schedule_week=?");
$countFor = static function (int $who) use ($eventCount, $weekKey): int {
    $eventCount->execute([$who, $weekKey]);
    return (int) $eventCount->fetchColumn();
};
$weeklyWorker->run($friday->setTime(16, 59), $weeklyPolicy);
expect($countFor($owner) === 0, 'weekly reminders respect the Lagos reminder clock');
$weeklyWorker->run($friday->setTimezone(new DateTimeZone('UTC')), $weeklyPolicy);
expect($countFor($owner) === 1 && $countFor($otherId) === 1, 'Friday reminder includes drafts and keeps its intended Lagos week');
$weeklyWorker->run($friday, $weeklyPolicy);
expect($countFor($owner) === 1, 'Friday reminder deduplicates');
$weekModel->change($owner, $owner, $week, $days, 'submit', '', false, $friday);
$weeklyWorker->run($saturday, $weeklyPolicy);
$weeklyWorker->run($sunday, $weeklyPolicy);
$weeklyWorker->run($sunday, $weeklyPolicy);
expect($countFor($owner) === 1 && $countFor($otherId) === 3, 'Saturday and Sunday reminders are distinct, deduplicated and stop after confirmation');
expect($otherPortal->request('/notifications', 200)->contains('/staff/schedule?week=' . $week->format('o-\WW')),
    'in-app reminder links directly to the target week');
$weeklyWorker->run($week->setTime(17, 30), $weeklyPolicy);
expect($countFor($otherId) === 3, 'the existing started-week reminder does not follow an advance reminder');

$delivery = [];
$transport = null;
if ($smtpPort !== false && $smtpPort !== '') {
    $transport = new \Dtrms\Services\SmtpDelivery(
        array_replace($storedSettings->configuration(), ['smtp_host' => '127.0.0.1', 'smtp_port' => (int) $smtpPort, 'smtp_encryption' => 'tls']),
        ['base_url' => 'https://dtrms.example.test', 'relay_host' => '127.0.0.1', 'ca_file' => getenv('DTRMS_TEST_SMTP_CA_FILE') ?: '',
            'username' => '', 'password' => '']
    );
}
(new EmailQueue($db))->drain(static function (array $event) use (&$delivery, $weekKey, $transport, $otherId): string {
    if ($event['type'] === 'weekly_schedule_missing' && $event['week_start'] === $weekKey) {
        $delivery[] = (int) $event['user_id'];
        if ($transport && (int) $event['user_id'] === $otherId) {
            return $transport->send($event);
        }
    }
    return 'sent';
}, 2000);
expect(!in_array($owner, $delivery, true) && count(array_filter($delivery, static fn (int $who): bool => $who === $otherId)) === 3,
    'email worker skips the confirmed recipient and sends each eligible reminder to its transport');
$skipped = $db->prepare("SELECT q.last_result FROM email_queue q JOIN notification_events e ON e.id=q.notification_event_id
    WHERE e.user_id=? AND e.schedule_week=? AND e.type='weekly_schedule_missing'");
$skipped->execute([$owner, $weekKey]);
expect($skipped->fetchColumn() === 'schedule_already_confirmed', 'email queue records why the reminder was skipped');

if ($transport) {
    $journal = array_map(static fn (string $line): array => json_decode($line, true, 32, JSON_THROW_ON_ERROR),
        file(getenv('DTRMS_TEST_SMTP_JOURNAL'), FILE_IGNORE_NEW_LINES));
    $expectedLink = '/staff/schedule?week=' . $week->format('o-\WW');
    $matching = array_filter($journal, static fn (array $entry): bool => $entry['recipient'] === 'portal-2@example.test'
        && $entry['result'] === '250 Accepted'
        && (str_contains($entry['message'], $expectedLink) || str_contains(quoted_printable_decode($entry['message']), $expectedLink)));
    expect(count($matching) === 3, 'TLS relay accepted all three deduplicated reminders with the direct target week link');
}

echo "PASS: Lagos report timing, server-stamped duration, historical end times, and Friday–Sunday weekly schedule reminders\n";
