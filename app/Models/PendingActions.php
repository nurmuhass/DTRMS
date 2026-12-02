<?php
declare(strict_types=1);

namespace Dtrms\Models;

use Dtrms\Middleware\Access;
use Dtrms\Services\EmployeeLeave;
use Dtrms\Services\StaffLeaveManagement;
use PDO;

final class PendingActions
{
    private const LIMIT = 20;

    public function __construct(private PDO $db)
    {
    }

    public function forDashboard(array $actor, string $dashboard): array
    {
        $id = (int)$actor['id'];
        $panels = [];
        if ($dashboard==='hr') {
            $panels[] = $this->panel('HR',$this->hr($actor),$actor);
        }
        if ($dashboard==='supervisor' && Access::permits($actor,'supervisor_workspace','supervisor')) {
            $sources = [$this->reports(false)];
            if (Access::permits($actor,'portal_access')) {
                $sources[] = $this->leave('supervisor');
            }
            $panels[] = $this->panel('Supervisor',$sources,$actor);
        }
        if (in_array($dashboard,['staff','supervisor'],true) && $this->isHod($id)) {
            $panels[] = $this->panel('HOD',Access::permits($actor,'portal_access')?[$this->leave('hod')]:[],$actor);
        }
        return $panels;
    }

    private function isHod(int $id): bool
    {
        $query = $this->db->prepare('SELECT 1 FROM departments WHERE hod_id=? AND is_active LIMIT 1');
        $query->execute([$id]);
        return (bool)$query->fetchColumn();
    }

    private function hr(array $actor): array
    {
        $sources = [];
        $manager = Access::permits($actor,StaffLeaveManagement::PERMISSION,StaffLeaveManagement::ROLE);
        $portal = Access::permits($actor,'portal_access');
        if ($portal && Access::permits($actor,EmployeeLeave::HR)) {
            $sources[] = $this->leave('hr',$manager);
        }
        $decidesReports = Access::permits($actor,HrReviews::READ,HrReviews::ROLES) && Access::permits($actor,HrReviews::DECIDE,HrReviews::ROLES);
        if ($decidesReports) {
            $sources[] = $this->reports(true);
        }
        if ($portal && $decidesReports) {
            $sources[] = "SELECT a.id,a.staff_id,a.department_id,NULL AS position,'Scheduled-day absence' AS kind,
                a.scheduled_date AS start_date,a.scheduled_date AS end_date,
                IF(a.status='pending',a.created_at,r.submitted_at) AS received_at,
                IF(a.status='pending','Awaiting HR decision','Report conflict awaiting acknowledgment') AS stage,
                IF(a.status='pending','Review absence','Review conflict') AS action,'/absences?id=' AS path
                FROM staff_absence_requests a LEFT JOIN daily_reports r ON r.id=a.conflict_report_id
                WHERE a.status='pending' OR (a.status='approved' AND a.conflict_report_id IS NOT NULL AND a.conflict_reviewed_at IS NULL)";
        }
        if ($manager) {
            $sources[] = "SELECT l.id,l.user_id,l2.department_id,NULL,CONCAT('HR-registered ',l.leave_type,' leave'),
                l.start_date,l.end_date,l.created_at,'Awaiting HR decision','Review registered leave','/hr-manager/leaves/view?id='
                FROM staff_leaves l JOIN users l2 ON l2.id=l.user_id
                WHERE l.status='pending' AND NOT EXISTS (SELECT 1 FROM employee_leave_requests e WHERE e.approved_leave_id=l.id)";
        }
        return $sources;
    }

    private function reports(bool $hr): string
    {
        $stage = $hr?'hr':'supervisor';
        $label = $hr?'Awaiting HR approval':'Awaiting supervisor approval';
        $path = $hr?'/hr/reports/view?id=':'/supervisor/report?id=';
        $received = $hr?'s.created_at':'v.submitted_at';
        $scope = $hr ? "JOIN report_approvals s ON s.report_id=r.id AND s.revision_number=v.revision_number
            AND s.stage='supervisor' AND s.decision='approved' WHERE r.status IN ('pending_hr','supervisor_approved')"
            : "JOIN effective_staff_supervisors a ON a.staff_id=r.staff_id AND a.supervisor_id=(SELECT id FROM current_actor)
                WHERE r.status='submitted'";
        return "SELECT r.id,r.staff_id,r.department_id,NULL,'Daily report',r.report_date,r.report_date,$received,
            '$label','Review report','$path' FROM daily_reports r
            JOIN report_revisions v ON v.report_id=r.id AND v.revision_number=(
                SELECT MAX(latest.revision_number) FROM report_revisions latest WHERE latest.report_id=r.id)
            $scope AND r.staff_id<>(SELECT id FROM current_actor) AND NOT EXISTS (SELECT 1 FROM report_approvals done
                WHERE done.report_id=r.id AND done.revision_number=v.revision_number AND done.stage='$stage')";
    }

    private function leave(string $role, bool $manager = false): string
    {
        $proof = "EXISTS (SELECT 1 FROM employee_leave_history h WHERE h.request_id=l.id
            AND h.stage='control' AND h.action='approve' AND h.request_version>(
                SELECT COALESCE(MAX(reset.request_version),0) FROM employee_leave_history reset
                WHERE reset.request_id=l.id AND reset.action='restarted'))";
        $legacy = $manager ? " OR (l.type_code<>'annual' AND l.stage IN ('control','final') AND l.approved_leave_id IS NULL
            AND EXISTS (SELECT 1 FROM employee_leave_history h WHERE h.request_id=l.id AND h.revision=l.revision
                AND h.stage='hr' AND h.action='approve'))" : '';
        $scope = match($role) {
            'hr'=>"AND (l.stage='hr' OR (l.stage='final' AND l.type_code='annual' AND $proof)$legacy)",
            'hod'=>"AND l.stage='hod' AND l.hod_id=(SELECT id FROM current_actor) AND EXISTS (SELECT 1 FROM departments d JOIN users owner ON owner.department_id=d.id
                JOIN users hod ON hod.id=d.hod_id AND hod.is_active AND hod.department_id=d.id
                WHERE owner.id=l.user_id AND hod.id=l.hod_id)",
            'supervisor'=>"AND l.stage='supervisor' AND l.supervisor_id=(SELECT id FROM current_actor) AND l.supervisor_id=(
                SELECT COALESCE(direct.id,primary_reviewer.id) FROM users owner
                LEFT JOIN departments d ON d.id=owner.department_id
                LEFT JOIN supervisor_assignments a ON a.current_staff_id=owner.id
                LEFT JOIN users direct ON direct.id=a.supervisor_id AND direct.is_active
                LEFT JOIN department_supervisors p ON p.active_primary=d.id AND a.id IS NULL
                LEFT JOIN users primary_reviewer ON primary_reviewer.id=p.supervisor_id AND primary_reviewer.is_active
                WHERE owner.id=l.user_id)",
        };
        return "SELECT l.id,l.user_id,l.department_id,l.employee_position,COALESCE(l.type_label,p.label),l.start_date,l.end_date,
            COALESCE((SELECT h.acted_at FROM employee_leave_history h WHERE h.request_id=l.id ORDER BY h.id DESC LIMIT 1),l.created_at),
            CASE WHEN l.stage='hr' AND (SELECT h.action='return' FROM employee_leave_history h WHERE h.request_id=l.id
                    ORDER BY h.id DESC LIMIT 1) THEN 'Returned to HR for clarification'
                WHEN l.stage='hr' AND l.type_code='annual' THEN 'Initial HR approval'
                WHEN l.stage='hr' THEN 'Final HR approval'
                WHEN l.stage='final' AND l.type_code='annual' THEN 'HR final processing'
                WHEN l.stage='hod' THEN 'Awaiting HOD approval'
                WHEN l.stage='supervisor' THEN 'Awaiting supervisor approval'
                ELSE 'Legacy routing correction' END,
            CASE WHEN l.stage='final' AND l.type_code='annual' THEN 'Continue processing'
                WHEN l.stage IN ('final','control') THEN 'Correct pending routing' ELSE 'Review leave' END,
            '/leave/view?id='
            FROM employee_leave_requests l JOIN employee_leave_policies p ON p.code=l.type_code
            WHERE l.user_id<>(SELECT id FROM current_actor) $scope";
    }

    private function panel(string $role,array $sources,array $actor): array
    {
        $rows = [];
        if ($sources) {
            $sql = implode(' UNION ALL ',$sources);
            $query = $this->db->prepare("WITH current_actor AS (SELECT CAST(? AS UNSIGNED) AS id),
                actions(id,employee_id,department_id,position,kind,start_date,end_date,received_at,stage,action,path)
                AS ($sql)
                SELECT a.*,u.name,u.staff_id,d.name AS department,
                    COALESCE(NULLIF(a.position,''),(SELECT v.name FROM employee_position_assignments pa
                        JOIN employee_position_versions v ON v.position_id=pa.position_id AND v.effective_from<=a.start_date
                        WHERE pa.user_id=a.employee_id AND pa.effective_from<=a.start_date
                        ORDER BY pa.effective_from DESC,v.effective_from DESC LIMIT 1),u.job_title) AS display_position,
                    COUNT(*) OVER() AS total
                FROM actions a JOIN users u ON u.id=a.employee_id LEFT JOIN departments d ON d.id=a.department_id
                ORDER BY a.received_at DESC,a.path,a.id DESC LIMIT " . self::LIMIT);
            $query->execute([(int)$actor['id']]);
            $rows = $query->fetchAll();
        }
        return ['title'=>"Pending $role Actions",'rows'=>$rows,'total'=>(int)($rows[0]['total'] ?? 0)];
    }
}
