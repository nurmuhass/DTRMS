<?php
declare(strict_types=1);

namespace Dtrms\Models;

use DomainException;
use Dtrms\Core\Database;
use Dtrms\Middleware\Access;
use Dtrms\Services\DailyReporting;
use Dtrms\Services\EmployeeLeave;
use Dtrms\Services\EmployeeLeaveCalendar;
use PDO;
use PDOStatement;

final class EmployeePositions
{
    public const PERMISSION = 'hr_manage_organization';
    public const ROLE = 'hr_manager';

    public function __construct(private PDO $db)
    {
    }

    public function positions(string $date): array
    {
        return $this->query('SELECT p.id,p.code,v.* FROM employee_positions p JOIN employee_position_versions v
            ON v.position_id=p.id AND v.effective_from=(SELECT MAX(x.effective_from) FROM employee_position_versions x
                WHERE x.position_id=p.id AND x.effective_from<=?) ORDER BY FIELD(v.grade,\'senior\',\'intermediate\',\'junior\'),v.name',[$date])->fetchAll();
    }

    public function position(int $id,string $date): ?array
    {
        return $this->query('SELECT * FROM employee_position_versions WHERE position_id=? AND effective_from<=?
            ORDER BY effective_from DESC LIMIT 1',[$id,$date])->fetch() ?: null;
    }

    public function versions(int $position): array
    {
        return $this->query('SELECT v.*,u.name AS changer FROM employee_position_versions v
            LEFT JOIN users u ON u.id=v.changed_by WHERE v.position_id=? ORDER BY v.effective_from DESC',[$position])->fetchAll();
    }

    public function forEmployee(int $id,string $date): ?array
    {
        return $this->query('SELECT a.effective_from AS assigned_from,v.* FROM employee_position_assignments a
            JOIN employee_position_versions v ON v.position_id=a.position_id AND v.effective_from=(
                SELECT MAX(effective_from) FROM employee_position_versions WHERE position_id=a.position_id AND effective_from<=?)
            WHERE a.user_id=? AND a.effective_from<=? ORDER BY a.effective_from DESC LIMIT 1',[$date,$id,$date])->fetch() ?: null;
    }

    public function verification(int $employee, string $date): ?array
    {
        $position = $this->forEmployee($employee,$date);
        if ($position!==null && !$position['is_active']) {
            return null;
        }
        $row = $this->query('SELECT * FROM employee_classification_verifications WHERE user_id=? AND effective_from<=?
            AND position_id <=> ? AND position_assigned_from <=> ? ORDER BY effective_from DESC,id DESC LIMIT 1',
            [$employee,$date,$position['position_id'] ?? null,$position['assigned_from'] ?? null])->fetch();
        if (!$row || $position===null) {
            return $row ?: null;
        }
        // Verification authorizes the assignment. The catalogue supplies the terms for this date.
        return array_replace($row,[
            'name'=>$position['name'],'grade'=>$position['grade'],'annual_days'=>$position['annual_days'],
            'allowance_amount'=>$position['allowance_amount'],'position_version_from'=>$position['effective_from'],
        ]);
    }

    public function verifications(int $employee): array
    {
        return $this->query('SELECT v.*,u.name AS verifier FROM employee_classification_verifications v
            JOIN users u ON u.id=v.verified_by WHERE v.user_id=? ORDER BY v.effective_from DESC,v.id DESC',[$employee])->fetchAll();
    }

    public function verify(array $actor, int $employee, array $input): void
    {
        self::authorize($actor);
        $date = $input['effective_from'] ?? null;
        if (!is_string($date) || !DailyReporting::validDate($date)) {
            throw new DomainException('Choose a valid classification effective date.');
        }
        $reason = EmployeeLeave::text($input['reason'] ?? null,500,'verification evidence or reason');
        Database::transaction($this->db,function () use ($actor,$employee,$input,$date,$reason): void {
            $this->query('SELECT id FROM users WHERE id=? FOR UPDATE',[$employee])->fetchColumn();
            if (!$this->employee($employee,$actor) || $employee===(int)$actor['id']) {
                throw new DomainException('Employee unavailable for classification verification.',403);
            }
            $position = $this->forEmployee($employee,$date);
            if ($position && !$position['is_active']) {
                throw new DomainException('Assign an active position before verifying these terms.',409);
            }
            $grade = $position['grade'] ?? $input['grade'] ?? null;
            $days = $position['annual_days'] ?? filter_var($input['annual_days'] ?? null,FILTER_VALIDATE_INT,
                ['options'=>['min_range'=>0,'max_range'=>366]]);
            $amount = $position['allowance_amount'] ?? $input['allowance_amount'] ?? null;
            if (!is_string($grade) || !isset(EmployeeLeaveCalendar::GRADES[$grade]) || $days===false
                || !is_string($amount) || !preg_match('/\A[0-9]{1,12}(?:\.[0-9]{1,2})?\z/',$amount)) {
                throw new DomainException('Specify the verified grade, annual days and allowance amount.');
            }
            $this->recordVerification($actor,$employee,$date,$position,$grade,(int)$days,$amount,$reason);
        });
    }

    private function recordVerification(array $actor,int $employee,string $date,?array $position,string $grade,int $days,
        string $amount,string $reason): void
    {
        $this->query('INSERT INTO employee_classification_verifications
            (user_id,effective_from,grade,position_id,position_version_from,position_assigned_from,annual_days,allowance_amount,verified_by,reason)
            VALUES (?,?,?,?,?,?,?,?,?,?)',[$employee,$date,$grade,$position['position_id'] ?? null,
            $position['effective_from'] ?? null,$position['assigned_from'] ?? null,$days,$amount,$actor['id'],$reason]);
        (new UserAccount($this->db))->audit('employee_classification_verified',(int)$actor['id'],$employee,
            'employee_classification',(int)$this->db->lastInsertId(),['effective_from'=>$date,'reason'=>$reason]);
    }

    public function openingReconciliations(int $employee): array
    {
        return $this->query('SELECT r.*,u.name AS reviewer FROM employee_leave_opening_reconciliations r
            JOIN users u ON u.id=r.recorded_by WHERE r.user_id=? ORDER BY r.leave_year DESC,r.id DESC',[$employee])->fetchAll();
    }

    public function reconcileOpening(array $actor, int $employee, array $input): void
    {
        self::authorize($actor);
        $year = filter_var($input['leave_year'] ?? null,FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1900,'max_range'=>(int)date('Y')]]);
        if ($year===false || !$this->employee($employee,$actor) || $employee===(int)$actor['id']) {
            throw new DomainException('Choose an eligible employee and leave year.',422);
        }
        $reason = EmployeeLeave::text($input['reason'] ?? null,500,'reconciliation evidence or reason');
        Database::transaction($this->db,function () use ($actor,$employee,$year,$reason): void {
            $this->query('SELECT id FROM users WHERE id=? FOR UPDATE',[$employee])->fetchColumn();
            $opening = $this->query('SELECT * FROM employee_leave_years WHERE user_id=? AND leave_year=? FOR UPDATE',
                [$employee,$year])->fetch();
            $calendar = new EmployeeLeaveCalendar($this->db);
            $date = $calendar->openingDate($employee,$year);
            $verified = $date===null ? null : $this->verification($employee,$date);
            if (!$opening || !$opening['finalized_at'] || !$verified) {
                throw new DomainException('A finalized opening and verified terms for its opening date are required.',409);
            }
            $annual = $calendar->balanceAt($employee,$verified['grade'],'annual',$year,$date)['entitlement'];
            $this->query('INSERT INTO employee_leave_opening_reconciliations
                (user_id,leave_year,verification_id,original_annual,reconciled_annual,reason,recorded_by)
                VALUES (?,?,?,?,?,?,?)',[$employee,$year,$verified['id'],$opening['opening_annual'],$annual,$reason,$actor['id']]);
            (new UserAccount($this->db))->audit('employee_leave_opening_reconciled',(int)$actor['id'],$employee,
                'employee_leave_opening',(int)$this->db->lastInsertId(),['year'=>$year,'reason'=>$reason,'annual'=>$annual]);
        });
    }

    public function history(int $id): array
    {
        return $this->query('SELECT a.*,v.name,u.name AS changer FROM employee_position_assignments a
            JOIN users u ON u.id=a.changed_by
            JOIN employee_position_versions v ON v.position_id=a.position_id AND v.effective_from=(
                SELECT MAX(effective_from) FROM employee_position_versions WHERE position_id=a.position_id AND effective_from<=a.effective_from)
            WHERE a.user_id=? ORDER BY a.effective_from DESC',[$id])->fetchAll();
    }

    public function staff(string $date,int $position=0,int $page=1,bool $officers=false,
        string $search='',int $department=0,string $status=''): array
    {
        return $this->query("SELECT roster.* FROM (
            SELECT u.id,u.name,u.staff_id,d.name AS department,a.position_id,v.name AS position_name,
            COALESCE(TRIM(u.job_title),'')='' AS missing_title,
            c.id IS NOT NULL AND ((a.position_id IS NULL AND c.position_id IS NULL)
                OR (v.is_active AND c.position_id=a.position_id AND c.position_assigned_from=a.effective_from)) AS verified,
            a.position_id IS NOT NULL AND (v.position_id IS NULL OR NOT v.is_active
                OR (c.id IS NOT NULL AND NOT (c.position_id <=> a.position_id AND c.position_assigned_from <=> a.effective_from))) AS conflict,
            EXISTS (SELECT 1 FROM employee_annual_allowances allowance
                WHERE allowance.user_id=u.id AND allowance.status='outstanding'
                    AND (allowance.amount IS NULL OR COALESCE(JSON_CONTAINS_PATH(allowance.position_terms,'one','$.verification_id'),0)=0)) AS unresolved
            FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN departments d ON d.id=u.department_id
            LEFT JOIN employee_position_assignments a ON a.user_id=u.id AND a.effective_from=(
                SELECT MAX(effective_from) FROM employee_position_assignments WHERE user_id=u.id AND effective_from<=?)
            LEFT JOIN employee_position_versions v ON v.position_id=a.position_id AND v.effective_from=(
                SELECT MAX(effective_from) FROM employee_position_versions WHERE position_id=a.position_id AND effective_from<=?)
            LEFT JOIN employee_classification_verifications c ON c.id=(SELECT latest.id FROM employee_classification_verifications latest
                WHERE latest.user_id=u.id AND latest.effective_from<=? AND latest.position_id <=> a.position_id
                AND latest.position_assigned_from <=> a.effective_from ORDER BY latest.effective_from DESC,latest.id DESC LIMIT 1)
            WHERE (r.code IN ('staff','supervisor') OR (? AND r.code IN ('hr_officer','internal_control')))
                AND (?=0 OR a.position_id=?) AND (?=0 OR u.department_id=?)
                AND (?='' OR INSTR(u.name,?)>0 OR INSTR(u.staff_id,?)>0)
            ) roster WHERE CASE ? WHEN 'verified' THEN verified WHEN 'pending' THEN NOT COALESCE(verified,0)
                WHEN 'title' THEN missing_title WHEN 'position' THEN position_id IS NULL WHEN 'conflict' THEN conflict
                WHEN 'allowance' THEN unresolved ELSE TRUE END
            ORDER BY position_name IS NULL,position_name,position_id,name,id LIMIT 26 OFFSET " . (($page-1)*25),
            [$date,$date,$date,(int)$officers,$position,$position,$department,$department,$search,$search,$search,$status])->fetchAll();
    }

    public function departments(): array
    {
        return $this->query('SELECT id,name FROM departments ORDER BY name,id',[])->fetchAll();
    }

    public function employee(int $id,array $actor): ?array
    {
        $row = $this->query('SELECT u.id,u.name,u.staff_id,u.job_title,u.leave_grade,r.code AS role_code,d.name AS department,
            hod.name AS hod,COALESCE(direct.name,primary_reviewer.name) AS supervisor
            FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN departments d ON d.id=u.department_id
            LEFT JOIN users hod ON hod.id=d.hod_id
            LEFT JOIN supervisor_assignments a ON a.current_staff_id=u.id LEFT JOIN users direct ON direct.id=a.supervisor_id
            LEFT JOIN department_supervisors p ON p.active_primary=d.id LEFT JOIN users primary_reviewer ON primary_reviewer.id=p.supervisor_id
            WHERE u.id=?',[$id])->fetch();
        return $row && \Dtrms\Services\HrManagement::canManageRole($actor,$row['role_code']) ? $row : null;
    }

    public function save(array $actor,int $id,array $input): int
    {
        self::authorize($actor);
        $name = EmployeeLeave::text($input['name'] ?? null,120,'position name');
        $grade = $input['grade'] ?? null;
        $days = filter_var($input['days'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>366]]);
        $amount = $input['amount'] ?? null;
        $active = $input['active'] ?? null;
        $date = self::effectiveDate($input['effective_from'] ?? null);
        $reason = EmployeeLeave::text($input['reason'] ?? null,500,'change reason');
        if (!is_string($grade) || !isset(EmployeeLeaveCalendar::GRADES[$grade]) || $days===false
            || !is_string($amount) || !preg_match('/\A[0-9]{1,12}(?:\.[0-9]{1,2})?\z/',$amount)
            || !in_array($active,['0','1'],true)) {
            throw new DomainException('Choose a category, annual entitlement and a valid naira amount with up to two decimal places.');
        }
        return Database::transaction($this->db,function () use ($actor,$id,$name,$grade,$days,$amount,$active,$date,$reason): int {
            if ($id) {
                if (!$this->query('SELECT id FROM employee_positions WHERE id=? FOR UPDATE',[$id])->fetchColumn()) {
                    throw new DomainException('Position unavailable.',404);
                }
            } else {
                $this->query('INSERT INTO employee_positions(code) VALUES (?)',['hr_' . bin2hex(random_bytes(12))]);
                $id = (int)$this->db->lastInsertId();
            }
            $latest = $this->query('SELECT MAX(effective_from) FROM employee_position_versions WHERE position_id=?',[$id])->fetchColumn();
            if ($latest && $date<=$latest) {
                throw new DomainException('Choose an effective date after the latest position version.',409);
            }
            $this->query('INSERT INTO employee_position_versions(position_id,effective_from,name,grade,annual_days,allowance_amount,is_active,changed_by,reason)
                VALUES (?,?,?,?,?,?,?,?,?)',[$id,$date,$name,$grade,$days,$amount,$active,$actor['id'],$reason]);
            (new UserAccount($this->db))->audit('employee_position_version_created',(int)$actor['id'],null,'employee_position',$id,[
                'effective_from'=>$date,'name'=>$name,'grade'=>$grade,'annual_days'=>$days,'allowance_amount'=>$amount,'active'=>$active,'reason'=>$reason,
            ]);
            return $id;
        });
    }

    public function assign(array $actor,int $employee,int $position,array $input): void
    {
        self::authorize($actor);
        $date = self::effectiveDate($input['effective_from'] ?? null);
        $reason = EmployeeLeave::text($input['reason'] ?? null,500,'assignment reason');
        $assign = function () use ($actor,$employee,$position,$date,$reason): void {
            $this->query('SELECT id FROM users WHERE id=? FOR UPDATE',[$employee])->fetchColumn();
            if (!$this->employee($employee,$actor)) {
                throw new DomainException('Employee unavailable.',404);
            }
            $this->query('SELECT id FROM employee_positions WHERE id=? FOR SHARE',[$position])->fetchColumn();
            $terms = $this->position($position,$date);
            if (!$terms || !$terms['is_active']) {
                throw new DomainException('Choose a position that is active on the effective date.');
            }
            $latest = $this->query('SELECT position_id,effective_from FROM employee_position_assignments WHERE user_id=?
                ORDER BY effective_from DESC LIMIT 1',[$employee])->fetch();
            if ($latest && ($date<=$latest['effective_from'] || $position===(int)$latest['position_id'])) {
                throw new DomainException('Choose a different position and a date after the latest assignment.',409);
            }
            $this->query('INSERT INTO employee_position_assignments(user_id,effective_from,position_id,changed_by,reason) VALUES (?,?,?,?,?)',
                [$employee,$date,$position,$actor['id'],$reason]);
            (new UserAccount($this->db))->audit('employee_position_assigned',(int)$actor['id'],$employee,'employee_position',$position,[
                'previous_position'=>$latest['position_id'] ?? null,'effective_from'=>$date,'reason'=>$reason,
            ]);
            $this->recordVerification($actor,$employee,$date,$terms + ['assigned_from'=>$date],$terms['grade'],
                (int)$terms['annual_days'],$terms['allowance_amount'],$reason);
        };
        if ($this->db->inTransaction()) {
            $assign();
        } else {
            Database::transaction($this->db,$assign);
        }
    }

    public static function effectiveDate(mixed $input): string
    {
        if (!is_string($input) || !DailyReporting::validDate($input) || $input<date('Y-m-d')) {
            throw new DomainException('Choose an effective date today or later.');
        }
        return $input;
    }

    private static function authorize(array $actor): void
    {
        if (!Access::permits($actor,self::PERMISSION,self::ROLE)) {
            throw new DomainException('Position management is unavailable to your account.',403);
        }
    }

    private function query(string $sql,array $args): PDOStatement
    {
        $query = $this->db->prepare($sql);
        $query->execute($args);
        return $query;
    }
}
