<?php
declare(strict_types=1);

namespace Dtrms\Services;

use DateTimeImmutable;
use DomainException;
use Dtrms\Core\Database;
use Dtrms\Models\StaffReports;
use Dtrms\Models\Notifications;
use Dtrms\Models\UserAccount;
use Dtrms\Models\StaffWorkSchedules;
use Dtrms\Models\SubmissionMonitoring;
use Dtrms\Models\SystemConfiguration;
use PDO;
use PDOException;

final class DailyReporting
{
    public const RETURNED = ['returned', 'returned_by_supervisor', 'returned_by_hr'];
    public const EDITABLE = ['draft', ...self::RETURNED];
    public const TEXT_LIMIT = 4000;
    public const EARLY_WARNING = 'You are submitting your daily report before the normal closing time of 5:00 PM. Please explain why you are closing early or submitting this report now.';
    public const BACKDATED_WARNING = 'You are submitting a report for a previous workday. Please explain why this report is being submitted late.';

    public function __construct(private PDO $db, private StaffReports $reports)
    {
    }

    public static function validDate(string $date): bool
    {
        return preg_match('/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    public static function dateLimit(?array $profile, DateTimeImmutable $today): string
    {
        return max($today->format('Y-m-d'), $profile['future_reports_through'] ?? '');
    }

    public function save(int $staff, ?int $id, array $input, bool $submit, DateTimeImmutable $now, ?string $opened = null): int
    {
        $now = $now->setTimezone(new \DateTimeZone('Africa/Lagos'));
        $utc = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        try {
            return Database::transaction($this->db, function () use ($staff, $id, $input, $submit, $now, $utc, $opened): int {
                $profile = $this->reports->lockProfile($staff);
                if (!$profile || !$profile['staff_code'] || !$profile['department_active']) {
                    throw new DomainException('Ask HR to assign your staff ID and an active department before saving a report.');
                }
                $existing = $id === null ? null : $this->reports->find($staff, $id, true);
                if ($id !== null && (!$existing || !in_array($existing['status'], self::EDITABLE, true))) {
                    throw new DomainException('This report is no longer available for editing.');
                }
                if ($existing && (string) $existing['lock_version'] !== $input['lock_version']) {
                    throw new DomainException('This report changed since you opened it. Reload it before saving your changes.');
                }

                $record = $this->validate($input, $profile, $submit, $now, $existing);
                $record['entry_opened_at'] = $existing ? $existing['entry_opened_at'] : $opened;
                $record['work_ended_at'] = $existing && $existing['report_date']===$record['report_date']
                    ? $existing['work_ended_at'] : null;
                $record['submission_timing'] = $existing && $existing['report_date']===$record['report_date'] ? $existing['submission_timing'] : null;
                if ($submit) {
                    $record['submission_timing'] = $record['report_date'] < $now->format('Y-m-d') ? 'backdated'
                        : ($record['report_date'] > $now->format('Y-m-d') ? 'authorized_future'
                            : ($now < $now->setTime(17, 0) ? 'early' : 'normal'));
                    if ($record['report_date'] === $now->format('Y-m-d')) {
                        $record['work_ended_at'] ??= $utc;
                    }
                }
                $started = $existing['entry_corrected_at'] ?? $record['entry_opened_at'];
                if ($record['work_ended_at'] !== null) {
                    $end = self::utcTimestamp($record['work_ended_at']);
                    $record['work_end_time'] = $end->setTimezone($now->getTimezone())->format('H:i:s');
                    $record['working_minutes'] = self::duration($started, $record['work_ended_at'], $record['report_date']);
                    $record['overnight'] = 0;
                } elseif ($record['report_date'] < $now->format('Y-m-d') && $record['work_start_time']!==null && $record['work_end_time']!==null) {
                    [$record['working_minutes'],$record['overnight']] = $this->manualDuration(
                        $record['work_start_time'],$record['work_end_time'],(int)$profile['department_id']);
                    if ($submit && $record['overnight']
                        && (new DateTimeImmutable($record['report_date'] . ' ' . $record['work_end_time'],$now->getTimezone()))->modify('+1 day') > $now) {
                        throw new DomainException('Historical Time Ended cannot be in the future.');
                    }
                } else {
                    $record['working_minutes'] = !$submit && $existing && $existing['work_end_time'] === $record['work_end_time']
                        ? $existing['working_minutes'] : null;
                    $record['overnight'] = $record['working_minutes'] === null ? 0 : $existing['overnight'];
                }
                $returned = $existing && in_array($existing['status'], self::RETURNED, true);
                if ($returned && $existing['report_date'] !== $record['report_date']) {
                    throw new DomainException('Keep the original reporting date when correcting a returned report.');
                }
                if ($submit && !$this->reports->hasSupervisor($staff)) {
                    throw new DomainException('Ask HR to assign an active supervisor before submitting. You can still save a draft.');
                }

                if ($submit && !$existing && $record['report_date']===$now->format('Y-m-d') && $started===null) {
                    throw new DomainException('Reopen New Daily Report to capture the current-day start time.');
                }
                $revision = $id === null ? 0 : $this->reports->latestRevision($id);
                if ($returned && $revision === 0) {
                    // Preserve older returned records that predate submission snapshots.
                    $this->reports->snapshot((int) $existing['id'], ++$revision, $staff, $existing, $existing['submitted_at']);
                }

                $absences = new StaffAbsences($this->db);
                $absenceMonitor = null;
                if ($submit && $absences->hasApproval($staff,$record['report_date'])) {
                    $deadline = (new SystemConfiguration($this->db))->configuration()['report_deadline'];
                    $absenceMonitor = new SubmissionMonitoring($this->db,new StaffWorkSchedules($this->db),$deadline);
                    $before = StaffAbsences::impact($absenceMonitor,$staff,new DateTimeImmutable($record['report_date'],$now->getTimezone()),$now);
                }
                $submittedAt = $submit ? $utc : null;
                $id = $this->reports->writeReport($staff, $existing, $record, $submittedAt);
                $event = 'report_draft_saved';
                if ($submit) {
                    $this->reports->snapshot($id, ++$revision, $staff, $record, $submittedAt);
                    (new Notifications($this->db))->submission($staff, $id, $revision);
                    (new LeaveReportConflicts($this->db))->forReport($staff,$id,$record['report_date'],$staff,$now);
                    if ($absenceMonitor) {
                        $absences->flagReport($staff,$record['report_date'],$id,$now,$absenceMonitor,$before);
                    }
                    $event = $returned ? 'report_resubmitted' : 'report_submitted';
                } elseif ($returned) {
                    $event = 'report_corrections_saved';
                }
                (new UserAccount($this->db))->audit($event, $staff, $staff, 'daily_report', $id, [
                    'report_date' => $record['report_date'], 'submission_revision' => $submit ? $revision : null, 'entry_opened_at' => $record['entry_opened_at'],
                    'work_start_time' => $record['work_start_time'], 'work_end_time' => $record['work_end_time'],
                    'work_ended_at' => $record['work_ended_at'], 'submission_timing' => $record['submission_timing'],
                ]);

                return $id;
            });
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('A report already exists for this reporting date. Open it from My reports.', 0, $error);
            }
            if ($error->getCode() === '45000') {
                throw new DomainException('An active supervisor assignment is required before submission.', 0, $error);
            }
            throw $error;
        }
    }

    private function validate(array $input, array $profile, bool $required, DateTimeImmutable $now, ?array $existing): array
    {
        $date = $input['report_date'];
        if (!self::validDate($date)) {
            throw new DomainException('Enter a valid reporting date.');
        }
        if ($date > self::dateLimit($profile, $now)) {
            throw new DomainException('The reporting date exceeds your authorized date limit.');
        }

        $today = $now->format('Y-m-d');
        $information = self::reportText($input['additional_information'] ?? '', 'Additional information', false);
        if ($required && $information === null) {
            if ($date < $today) {
                throw new DomainException(self::BACKDATED_WARNING);
            }
            if ($date === $today && $now < $now->setTime(17, 0)) {
                throw new DomainException(self::EARLY_WARNING);
            }
        }
        $fixed = $existing && $existing['report_date']===$date && !empty($existing['work_ended_at']);
        $manualEnd = $date !== $today && !$fixed;
        $end = $manualEnd ? self::time($input['work_end_time'] ?? '', 'Time ended', $required) : null;
        $start = $date<$today && !$fixed ? self::time($input['work_start_time'] ?? '', 'historical Time Started Work',$required) : null;
        $declared = $input['declared'];
        if (!in_array($declared, ['', '1'], true) || ($required && $declared !== '1')) {
            throw new DomainException('Confirm the declaration before submitting.');
        }

        return [
            'department_id' => (int) $profile['department_id'],
            'report_date' => $date,
            'content' => self::reportText($input['content'], 'Work description', $required) ?? '',
            'work_start_time' => $start,
            'work_end_time' => $end,
            'additional_information' => $information,
            'achievement' => self::reportText($input['achievement'], 'Key achievement', $required),
            'challenges' => self::reportText($input['challenges'], 'Challenges encountered', $required),
            'declared' => (int) ($declared === '1'),
            'reporter_name' => $profile['name'],
            'reporter_staff_code' => $profile['staff_code'],
            'department_name_snapshot' => $profile['department'],
        ];
    }

    private function manualDuration(string $start,string $end,int $department): array
    {
        $startMinutes = (int)substr($start,0,2)*60 + (int)substr($start,3,2);
        $endMinutes = (int)substr($end,0,2)*60 + (int)substr($end,3,2);
        if ($endMinutes>$startMinutes) {
            return [$endMinutes-$startMinutes,0];
        }
        if ($endMinutes<$startMinutes) {
            $query = $this->db->prepare('SELECT earliest_arrival,latest_end FROM department_overnight_schedules WHERE department_id=?');
            $query->execute([$department]);
            $policy = $query->fetch();
            if ($policy && $start>=$policy['earliest_arrival'] && $end<=$policy['latest_end']) {
                return [1440-$startMinutes+$endMinutes,1];
            }
        }
        throw new DomainException('Historical Time Ended must be after Time Started Work. Overnight times require an approved department shift.');
    }

    public static function historicalDuration(?string $start, string $end, string $date): ?int
    {
        $lagos = new \DateTimeZone('Africa/Lagos');
        if ($start === null || self::utcTimestamp($start)->setTimezone($lagos)->format('Y-m-d') !== $date) {
            return null;
        }
        $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "$date $end", $lagos);
        if (!$local || $local->format('Y-m-d H:i:s') !== "$date $end") {
            throw new DomainException('Enter a valid historical Time Ended.');
        }
        return self::duration($start, $local->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $date);
    }

    public static function duration(?string $start, string $end, string $date): ?int
    {
        if ($start === null) {
            return null;
        }
        $started = self::utcTimestamp($start);
        $ended = self::utcTimestamp($end);
        if ($ended < $started) {
            throw new DomainException('Time started work must be at or before the recorded end.');
        }
        $lagos = new \DateTimeZone('Africa/Lagos');
        if ($started->setTimezone($lagos)->format('Y-m-d') !== $date || $ended->setTimezone($lagos)->format('Y-m-d') !== $date) {
            return null;
        }
        return intdiv($ended->getTimestamp() - $started->getTimestamp(), 60);
    }

    private static function utcTimestamp(string $value): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));
        if (!$parsed || $parsed->format('Y-m-d H:i:s') !== $value) {
            throw new DomainException('The system-recorded time is invalid. Contact HR for assistance.');
        }
        return $parsed;
    }

    private static function time(string $value, string $label, bool $required): ?string
    {
        if ($value === '' && !$required) {
            return null;
        }
        if (!preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $value)) {
            throw new DomainException("Enter a valid $label in hours and minutes.");
        }
        return $value . ':00';
    }

    private static function reportText(string $value, string $label, bool $required): ?string
    {
        $hasText = preg_match('/[^\p{Z}\s]/u', $value) === 1;
        if (!$hasText && !$required && preg_match('/^[\p{Z}\s]*$/u', $value) === 1) {
            return null;
        }
        if (!$hasText || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > self::TEXT_LIMIT
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
            throw new DomainException("$label must contain 1 to " . self::TEXT_LIMIT . ' characters and no unsupported control characters.');
        }
        return $value;
    }

}
