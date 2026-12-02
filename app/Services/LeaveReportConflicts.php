<?php
declare(strict_types=1);

namespace Dtrms\Services;

use DateTimeImmutable;
use Dtrms\Models\Notifications;
use Dtrms\Models\StaffWorkSchedules;
use Dtrms\Models\SubmissionMonitoring;
use Dtrms\Models\SystemConfiguration;
use Dtrms\Models\UserAccount;
use PDO;

final class LeaveReportConflicts
{
    public function __construct(private PDO $db)
    {
    }

    public function forReport(int $staff,int $report,string $date,int $actor,DateTimeImmutable $now): void
    {
        $query = $this->db->prepare("SELECT l.id,r.id AS application FROM staff_leaves l
            LEFT JOIN employee_leave_requests r ON r.approved_leave_id=l.id
            WHERE l.user_id=? AND l.status='approved' AND ? BETWEEN l.start_date AND l.end_date");
        $query->execute([$staff,$date]);
        $leaves = $query->fetchAll();
        if (!$leaves) {
            return;
        }
        $deadline = (new SystemConfiguration($this->db))->configuration()['report_deadline'];
        $monitor = new SubmissionMonitoring($this->db,new StaffWorkSchedules($this->db),$deadline);
        $day = $monitor->scheduledDay($staff,new DateTimeImmutable($date,$now->getTimezone()),$now);
        if (empty($day['eligible_day'])) {
            return;
        }

        $insert = $this->db->prepare('INSERT INTO employee_leave_report_conflicts(leave_id,report_id) VALUES (?,?)
            ON DUPLICATE KEY UPDATE report_id=employee_leave_report_conflicts.report_id');
        $hr = $this->db->query("SELECT u.id FROM users u JOIN role_permissions rp ON rp.role_id=u.role_id
            JOIN permissions p ON p.id=rp.permission_id WHERE u.is_active AND p.code='employee_leave_hr'")->fetchAll(PDO::FETCH_COLUMN);
        $notifications = new Notifications($this->db);
        foreach ($leaves as $leave) {
            $insert->execute([$leave['id'],$report]);
            if (!$insert->rowCount()) {
                continue;
            }
            (new UserAccount($this->db))->audit('leave_report_conflict',$actor,$staff,'staff_leave',(int)$leave['id'],[
                'report_id'=>$report,'report_date'=>$date,
            ]);
            foreach ($hr as $recipient) {
                $notifications->publish((int)$recipient,'leave_report_conflict',$report,$leave['id'] . ':' . $report,
                    message:"Daily report #$report was submitted for a scheduled date covered by approved leave.",
                    employeeLeave:$leave['application']?(int)$leave['application']:null);
            }
        }
    }

    public function forPeriod(int $staff,string $from,string $until,int $actor,DateTimeImmutable $now): void
    {
        $query = $this->db->prepare('SELECT id,report_date FROM daily_reports WHERE staff_id=? AND report_date BETWEEN ? AND ?
            AND submitted_at IS NOT NULL AND status NOT IN (\'draft\',\'cancelled\')');
        $query->execute([$staff,$from,$until]);
        foreach ($query->fetchAll() as $report) {
            $this->forReport($staff,(int)$report['id'],$report['report_date'],$actor,$now);
        }
    }
}
