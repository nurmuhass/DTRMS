<?php
declare(strict_types=1);

namespace Dtrms\Services;

use DateTimeImmutable;
use DomainException;
use Dtrms\Core\Database;
use Dtrms\Models\HrReviews;
use Dtrms\Models\Notifications;
use Dtrms\Models\SubmissionMonitoring;
use Dtrms\Models\UserAccount;
use PDO;

final class StaffAbsences
{
    public function __construct(private PDO $db)
    {
    }

    public function listing(array $actor, int $page): array
    {
        [$where, $args] = match ($actor['role_code']) {
            'staff' => ["a.staff_id=? AND a.status IN ('approved','rejected','cancelled')", [$actor['id']]],
            'supervisor' => ['a.submitted_by=?', [$actor['id']]],
            default => ['TRUE', []],
        };
        $size = 25;
        $count = (int) $this->query("SELECT COUNT(*) FROM staff_absence_requests a WHERE $where", $args)->fetchColumn();
        $pages = max(1, (int) ceil($count / $size));
        $page = max(1, min($page, $pages));
        $rows = $this->query("SELECT a.id,a.status,a.scheduled_date,a.conflict_report_id,a.conflict_reviewed_at,u.name
            FROM staff_absence_requests a JOIN users u ON u.id=a.staff_id WHERE $where
            ORDER BY (a.conflict_report_id IS NOT NULL AND a.conflict_reviewed_at IS NULL AND a.status='approved') DESC,
            (a.status='pending') DESC,a.id DESC LIMIT $size OFFSET " . (($page - 1) * $size), $args)->fetchAll();
        return compact('rows', 'count', 'pages', 'page');
    }

    public function assigned(int $supervisor): array
    {
        return $this->query("SELECT u.id,u.name,u.staff_id FROM effective_staff_supervisors a
            JOIN users u ON u.id=a.staff_id JOIN roles r ON r.id=u.role_id AND r.code='staff'
            JOIN departments d ON d.id=u.department_id AND d.is_active
            WHERE a.supervisor_id=? AND u.is_active ORDER BY u.name,u.id", [$supervisor])->fetchAll();
    }

    public function find(int $id): ?array
    {
        return $this->query('SELECT a.*,u.name,u.staff_id AS staff_code,d.name AS department,s.name AS supervisor,h.name AS reviewer
            FROM staff_absence_requests a JOIN users u ON u.id=a.staff_id JOIN departments d ON d.id=a.department_id
            JOIN users s ON s.id=a.submitted_by LEFT JOIN users h ON h.id=a.decided_by WHERE a.id=?', [$id])->fetch() ?: null;
    }

    public function history(int $id): array
    {
        return $this->query("SELECT a.event,a.created_at,a.metadata,u.name FROM audit_logs a
            LEFT JOIN users u ON u.id=a.actor_id WHERE a.object_type='staff_absence' AND a.object_id=? ORDER BY a.id", [$id])->fetchAll();
    }

    public function save(int $actor, int $staff, int $id, array $input, SubmissionMonitoring $monitor, DateTimeImmutable $now): int
    {
        $date = $input['date'] ?? null;
        if (!is_string($date) || !DailyReporting::validDate($date)) {
            throw new DomainException('Choose a valid scheduled date.');
        }
        $reason = self::text($input['reason'] ?? null, 500, true);
        $note = self::text($input['note'] ?? '', 2000);
        return Database::transaction($this->db, function () use ($actor, $staff, $id, $date, $reason, $note, $monitor, $now): int {
            $person = $this->query('SELECT id,department_id,is_active FROM users WHERE id=? FOR UPDATE', [$staff])->fetch();
            if ($person) {
                $this->query('SELECT id FROM departments WHERE id=? FOR SHARE',[$person['department_id']])->fetchColumn();
            }
            if (!$person || !in_array($staff, array_map('intval', array_column($this->assigned($actor), 'id')), true)) {
                throw new DomainException('This staff member is unavailable.', 404);
            }
            $old = $id ? $this->locked($id, $staff) : null;
            if ($id && (!$old || (int) $old['submitted_by'] !== $actor || $old['status'] !== 'pending')) {
                throw new DomainException('Only your pending requests can be edited.', 409);
            }
            $day = new DateTimeImmutable($date, $now->getTimezone());
            if (!(int) ($monitor->scheduledDay($staff, $day, $now)['eligible_day'] ?? 0)) {
                throw new DomainException('Choose a confirmed, scheduled workday for this staff member.');
            }
            if ($this->query('SELECT id FROM staff_absence_requests WHERE staff_id=? AND live_date=? AND id<>?', [$staff,$date,$id])->fetchColumn()) {
                throw new DomainException('A pending or approved request already exists for this date.', 409);
            }
            if ($old) {
                $this->query('UPDATE staff_absence_requests SET scheduled_date=?,reason=?,supervisor_note=? WHERE id=?', [$date,$reason,$note,$id]);
            } else {
                $this->query('INSERT INTO staff_absence_requests(staff_id,department_id,scheduled_date,submitted_by,reason,supervisor_note)
                    VALUES(?,?,?,?,?,?)', [$staff,$person['department_id'],$date,$actor,$reason,$note]);
                $id = (int) $this->db->lastInsertId();
            }
            $event = $old ? 'absence_updated' : 'absence_submitted';
            $change = $this->audit($event, $actor, $staff, $id, [
                'before' => $old ? array_intersect_key($old, array_flip(['scheduled_date','reason','supervisor_note'])) : null,
                'after' => ['scheduled_date'=>$date,'reason'=>$reason,'supervisor_note'=>$note],
            ]);
            $this->notifyHr('absence_pending', $id, $change);
            return $id;
        });
    }

    public function decide(array $actor, array $record, string $action, mixed $comment, bool $hr, SubmissionMonitoring $monitor, DateTimeImmutable $now): void
    {
        $comment = self::text($comment, 2000, in_array($action, ['reject','cancel','acknowledge'], true));
        $staff = (int) $record['staff_id'];
        $id = (int) $record['id'];
        Database::transaction($this->db, function () use ($actor,$action,$comment,$hr,$monitor,$now,$staff,$id): void {
            $this->query('SELECT id FROM users WHERE id=? FOR UPDATE', [$staff])->fetchColumn();
            $row = $this->locked($id, $staff);
            $actorId = (int) $actor['id'];
            if (!$row || (!$hr && ($action !== 'cancel' || (int) $row['submitted_by'] !== $actorId || $row['status'] !== 'pending'))) {
                throw new DomainException('This action is not available.', 403);
            }
            if ($action === 'acknowledge' && $hr && $row['status'] === 'approved' && $row['conflict_report_id'] && !$row['conflict_reviewed_at']) {
                $this->query('UPDATE staff_absence_requests SET conflict_reviewed_at=CURRENT_TIMESTAMP WHERE id=?', [$id]);
                $this->audit('absence_conflict_reviewed', $actorId, $staff, $id, ['comment'=>$comment,'report_id'=>$row['conflict_report_id']]);
                return;
            }

            $status = match ($action) {
                'approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled', default => null,
            };
            if ($status === null || ($row['status'] !== 'pending' && !($hr && $action === 'cancel' && $row['status'] === 'approved'))) {
                throw new DomainException('The request has already changed. Reload it before acting.', 409);
            }
            $date = new DateTimeImmutable($row['scheduled_date'], $now->getTimezone());
            $day = $monitor->scheduledDay($staff,$date,$now);
            if ($status === 'approved' && !(int) ($day['eligible_day'] ?? 0)) {
                throw new DomainException('This date is no longer a scheduled workday.', 409);
            }
            $before = self::impact($monitor,$staff,$date,$now);
            $this->query('UPDATE staff_absence_requests SET status=?,decided_by=?,decided_at=CURRENT_TIMESTAMP,hr_comments=? WHERE id=?',
                [$status,$hr ? $actorId : null,$hr ? $comment : null,$id]);
            $after = self::impact($monitor,$staff,$date,$now);
            $change = $this->audit('absence_' . $status,$actorId,$staff,$id,[
                'date'=>$row['scheduled_date'],'previous_status'=>$row['status'],'comment'=>$comment,
                'previous_decision'=>array_intersect_key($row,array_flip(['decided_by','decided_at','hr_comments'])),
                'compliance_before'=>$before,'compliance_after'=>$after,
            ]);
            if ($before !== $after) {
                (new WeeklyResults($this->db))->refresh($staff,$row['scheduled_date'],$row['scheduled_date'],$now,$actorId,'Absence request ' . $id . ' ' . $status . '.');
            }
            $notifications = new Notifications($this->db);
            foreach ([$staff,(int) $row['submitted_by']] as $recipient) {
                $notifications->publish($recipient,'absence_' . $status,null,$id . ':' . $change,$id);
            }
            if ($status === 'approved' && (int) ($day['actual'] ?? 0)) {
                $report = (int) $this->query('SELECT id FROM daily_reports WHERE staff_id=? AND report_date=?',[$staff,$row['scheduled_date']])->fetchColumn();
                $this->flagReport($staff,$row['scheduled_date'],$report,$now,$monitor,$before,$actorId);
            }
        });
    }

    // The report service and HR decisions both hold the staff row lock.
    public function flagReport(int $staff, string $date, int $report, DateTimeImmutable $now, SubmissionMonitoring $monitor, array $before, ?int $actor = null): void
    {
        $id = (int) $this->query("SELECT id FROM staff_absence_requests WHERE staff_id=? AND live_date=?
            AND status='approved' AND conflict_report_id IS NULL FOR UPDATE", [$staff,$date])->fetchColumn();
        if (!$id) {
            return;
        }
        $this->query('UPDATE staff_absence_requests SET conflict_report_id=? WHERE id=?', [$report,$id]);
        $after = self::impact($monitor,$staff,new DateTimeImmutable($date,$now->getTimezone()),$now);
        $change = $this->audit('absence_report_conflict',$actor ?? $staff,$staff,$id,[
            'report_id'=>$report,'date'=>$date,'compliance_before'=>$before,'compliance_after'=>$after,
        ]);
        $this->notifyHr('absence_conflict',$id,$change);
        if ($before !== $after) {
            (new WeeklyResults($this->db))->refresh($staff,$date,$date,$now,$actor ?? $staff,'Report and approved absence conflict for request ' . $id . '.');
        }
    }

    public function hasApproval(int $staff, string $date): bool
    {
        return (bool) $this->query("SELECT id FROM staff_absence_requests WHERE staff_id=? AND live_date=? AND status='approved'", [$staff,$date])->fetchColumn();
    }

    public static function impact(SubmissionMonitoring $monitor, int $staff, DateTimeImmutable $date, DateTimeImmutable $now): array
    {
        $week = WeeklyCompliance::week($date);
        $row = $monitor->dashboard(['staff'=>$staff],$week,$week->modify('+6 days'),$now)['rows'][0] ?? [];
        return array_intersect_key($row,array_flip(['expected','submitted','outstanding','percentage','absence_days','absence_dates']));
    }

    private function locked(int $id, int $staff): ?array
    {
        return $this->query('SELECT * FROM staff_absence_requests WHERE id=? AND staff_id=? FOR UPDATE', [$id,$staff])->fetch() ?: null;
    }

    private function notifyHr(string $event, int $id, int $change): void
    {
        $recipients = $this->query("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
            JOIN role_permissions rp ON rp.role_id=r.id JOIN permissions p ON p.id=rp.permission_id
            WHERE u.is_active AND r.code IN ('hr_manager','hr_officer') AND p.code=?", [HrReviews::READ])->fetchAll(PDO::FETCH_COLUMN);
        $notifications = new Notifications($this->db);
        foreach ($recipients as $recipient) {
            $notifications->publish((int) $recipient,$event,null,$id . ':' . $change,$id);
        }
    }

    private function audit(string $event, int $actor, int $staff, int $id, array $data): int
    {
        (new UserAccount($this->db))->audit($event,$actor,$staff,'staff_absence',$id,$data);
        return (int) $this->db->lastInsertId();
    }

    private static function text(mixed $value, int $limit, bool $required = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value,'UTF-8')
            || mb_strlen(trim($value),'UTF-8') > $limit || ($required && !preg_match('/[^\p{Z}\s]/u',$value))) {
            throw new DomainException("Enter valid text up to $limit characters in the required fields.");
        }
        return trim($value);
    }

    private function query(string $sql, array $args): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($args);
        return $statement;
    }
}
