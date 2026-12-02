<?php
declare(strict_types=1);

namespace Dtrms\Models;

use DomainException;
use Dtrms\Core\Database;
use PDO;

final class DepartmentSupervisors
{
    public function __construct(private PDO $db)
    {
    }

    public function candidates(): array
    {
        return $this->query("SELECT u.id,u.name FROM users u JOIN roles r ON r.id=u.role_id
            WHERE u.is_active AND r.code='supervisor' ORDER BY u.name,u.id")->fetchAll();
    }

    public function history(int $department): array
    {
        return $this->query('SELECT a.*,u.name FROM department_supervisors a JOIN users u ON u.id=a.supervisor_id
            WHERE a.department_id=? ORDER BY a.ended_at IS NOT NULL,a.id DESC',[$department])->fetchAll();
    }

    public function change(int $department, int $supervisor, string $role, int $actor): void
    {
        if (!$supervisor || !in_array($role,['primary','backup','remove'],true)) {
            throw new DomainException('Choose a supervisor and a valid assignment action.');
        }
        Database::transaction($this->db,function () use ($department,$supervisor,$role,$actor): void {
            if (!$this->query('SELECT id FROM departments WHERE id=? AND is_active FOR UPDATE',[$department])->fetchColumn()) {
                throw new DomainException('An active department is required.');
            }
            if ($role !== 'remove' && !$this->query("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
                WHERE u.id=? AND u.is_active AND r.code='supervisor' FOR SHARE",[$supervisor])->fetchColumn()) {
                throw new DomainException('Choose an active supervisor account.');
            }
            $current = $this->query('SELECT assignment_role FROM department_supervisors
                WHERE department_id=? AND active_supervisor=?',[$department,$supervisor])->fetchColumn();
            if ($current === $role || (!$current && $role === 'remove')) {
                return;
            }

            $retired = $this->query("SELECT id FROM department_supervisors WHERE department_id=? AND ended_at IS NULL
                AND (supervisor_id=? OR (?='primary' AND assignment_role='primary'))",[$department,$supervisor,$role])->fetchAll(PDO::FETCH_COLUMN);
            $this->query("UPDATE department_supervisors SET ended_at=CURRENT_TIMESTAMP,ended_by=?
                WHERE department_id=? AND ended_at IS NULL AND (supervisor_id=? OR (?='primary' AND assignment_role='primary'))",
                [$actor,$department,$supervisor,$role]);
            $assignment = null;
            if ($role !== 'remove') {
                $this->query('INSERT INTO department_supervisors(department_id,supervisor_id,assignment_role,assigned_by)
                    VALUES(?,?,?,?)',[$department,$supervisor,$role,$actor]);
                $assignment = (int) $this->db->lastInsertId();
            }
            (new UserAccount($this->db))->audit('department_supervision_changed',$actor,$supervisor,'department',$department,[
                'role'=>$role,'ended_assignments'=>$retired,'new_assignment'=>$assignment,
            ]);
        });
    }

    private function query(string $sql, array $params = []): \PDOStatement
    {
        $query = $this->db->prepare($sql);
        $query->execute($params);
        return $query;
    }
}
