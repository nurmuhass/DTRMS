<?php
declare(strict_types=1);

namespace Dtrms\Services;

use DateTimeImmutable;
use DomainException;
use Dtrms\Models\EmployeePositions;
use PDO;

final class EmployeeLeaveCalendar
{
    public const GRADES = ['senior' => 'Management / Senior', 'intermediate' => 'Intermediate', 'junior' => 'Junior'];

    public function __construct(private PDO $db)
    {
    }

    public function days(string $start, string $end, int $department): array
    {
        if (!DailyReporting::validDate($start) || !DailyReporting::validDate($end) || $start > $end) {
            throw new DomainException('Choose valid leave dates in chronological order.');
        }
        $from = new DateTimeImmutable($start);
        $until = new DateTimeImmutable($end);
        if ($until > $from->modify('+2 years')) {
            throw new DomainException('Choose a leave period of at most two years.');
        }
        $query = $this->db->prepare('SELECT holiday_date FROM work_holidays WHERE department_scope IN (0,?) AND holiday_date BETWEEN ? AND ?');
        $query->execute([$department, $start, $end]);
        $holidays = array_fill_keys($query->fetchAll(PDO::FETCH_COLUMN), true);
        $years = [];
        for ($day = $from; $day <= $until; $day = $day->modify('+1 day')) {
            if ((int) $day->format('N') <= 5 && !isset($holidays[$day->format('Y-m-d')])) {
                $year = (int) $day->format('Y');
                $years[$year] = ($years[$year] ?? 0) + 1;
            }
        }
        return $years;
    }

    public function policy(string $type,string $date): array
    {
        $query = $this->db->prepare('SELECT p.code,p.label,v.effective_from,v.rules FROM employee_leave_policies p
            JOIN employee_leave_policy_versions v ON v.code=p.code WHERE p.code=? AND v.effective_from<=?
            ORDER BY v.effective_from DESC LIMIT 1');
        $query->execute([$type,$date]);
        $row = $query->fetch();
        if (!$row) {
            throw new DomainException('Choose a valid leave type.');
        }
        $rules = json_decode($row['rules'],true,16,JSON_THROW_ON_ERROR);
        unset($row['rules']);
        return $rules + $row;
    }

    public function gradeAt(int $employee,string $fallback,string $date): string
    {
        $query = $this->db->prepare('SELECT grade FROM employee_legacy_leave_grades WHERE user_id=? AND effective_from<=?
            ORDER BY effective_from DESC LIMIT 1');
        $query->execute([$employee,$date]);
        return $query->fetchColumn() ?: $fallback;
    }

    public function balanceAt(int $employee,string $fallbackGrade,string $type,int $year,string $date,int $except=0,?array $snapshot=null): array
    {
        [$grade,$policy] = $this->termsAt($employee,$fallbackGrade,$type,$date,$snapshot);
        $limit = $policy[$grade . '_days'];
        if ($type==='annual' && $limit===null) {
            return $this->balance($employee,$grade,$policy,$year,$except) + ['classification_pending'=>true];
        }
        if ($limit!==null && $type==='annual') {
            $limit = $this->prorated($employee,$fallbackGrade,$date,(int)$limit,$policy);
            $carry = (int)($policy['carry_forward_days'] ?? 0);
            if ($carry>0 && $year>1900 && $this->employeeStart($employee,$date)<"$year-01-01") {
                $priorDate = ($year-1) . '-12-31';
                [$priorGrade,$priorPolicy] = $this->termsAt($employee,$fallbackGrade,$type,$priorDate);
                $previous = $this->balance($employee,$priorGrade,$priorPolicy,$year-1);
                $priorCap = $previous['entitlement']===null ? 0 : $this->prorated($employee,$fallbackGrade,$priorDate,(int)$previous['entitlement'],$priorPolicy);
                $limit += min($carry,max(0,$priorCap-$previous['taken']-$previous['pending']));
            }
            $policy[$grade . '_days'] = $limit;
        }
        return $this->balance($employee,$grade,$policy,$year,$except);
    }

    private function termsAt(int $employee,string $fallbackGrade,string $type,string $date,?array $snapshot=null): array
    {
        $verification = (new EmployeePositions($this->db))->verification($employee,$date);
        $terms = $snapshot && isset($snapshot['verification_id']) ? $snapshot : $verification;
        $grade = $terms['grade'] ?? $this->gradeAt($employee,$fallbackGrade,$date);
        $policy = $this->policy($type,$date);
        if ($type==='annual') {
            $policy[$grade . '_days'] = $terms['annual_days'] ?? null;
        }
        return [$grade,$policy];
    }

    private function prorated(int $employee,string $fallback,string $date,int $cap,array $policy): int
    {
        if (empty($policy['prorate'])) {
            return $cap;
        }
        $year = substr($date,0,4);
        $first = new DateTimeImmutable("$year-01-01");
        $end = $first->modify('+1 year');
        $start = new DateTimeImmutable(max($first->format('Y-m-d'),$this->employeeStart($employee,$date)));
        if ($start >= $end) {
            return 0;
        }
        $changes = $this->db->prepare("SELECT effective_from FROM employee_position_assignments WHERE user_id=?
            UNION SELECT v.effective_from FROM employee_position_versions v JOIN employee_position_assignments a
                ON a.position_id=v.position_id WHERE a.user_id=?
            UNION SELECT effective_from FROM employee_classification_verifications WHERE user_id=?
            UNION SELECT effective_from FROM employee_leave_policy_versions WHERE code='annual' ORDER BY effective_from");
        $changes->execute([$employee,$employee,$employee]);
        $startDate = $start->format('Y-m-d');
        $points = [$startDate];
        foreach ($changes->fetchAll(PDO::FETCH_COLUMN) as $point) {
            if ($point>$startDate && $point<$date) {
                $points[] = $point;
            }
        }
        if ($date>$startDate) {
            $points[] = $date;
        }
        $points[] = $end->format('Y-m-d');
        $weighted = 0;
        for ($i=0;$i<count($points)-1;$i++) {
            $days = (new DateTimeImmutable($points[$i]))->diff(new DateTimeImmutable($points[$i+1]))->days;
            if ($points[$i] >= $date) {
                $weighted += $cap*$days;
                continue;
            }
            [$grade,$terms] = $this->termsAt($employee,$fallback,'annual',$points[$i]);
            $weighted += (int)$terms[$grade . '_days']*$days;
        }
        return intdiv($weighted,$first->diff($end)->days);
    }

    private function employeeStart(int $employee,string $default): string
    {
        $query = $this->db->prepare('SELECT created_at FROM users WHERE id=?');
        $query->execute([$employee]);
        $created = $query->fetchColumn();
        return $created ? report_local_date($created) : $default;
    }

    public function openingDate(int $employee,int $year): ?string
    {
        $date = max("$year-01-01",$this->employeeStart($employee,"$year-01-01"));
        return $date <= "$year-12-31" ? $date : null;
    }

    public function openYear(int $employee,string $grade,int $year,?int $observedYear=null): void
    {
        $role = $this->db->prepare('SELECT r.code FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?');
        $role->execute([$employee]);
        if (EmployeeLeave::office(['role_code'=>$role->fetchColumn()])) {
            return;
        }
        $finalize = $year<=($observedYear ?? (int)date('Y'));
        $lookup = $this->db->prepare('SELECT finalized_at FROM employee_leave_years WHERE user_id=? AND leave_year=?');
        $lookup->execute([$employee,$year]);
        $existing = $lookup->fetch();
        if ($existing && (!$finalize || $existing['finalized_at']!==null)) {
            return;
        }
        $date = $this->openingDate($employee,$year);
        $position = $date!==null ? (new EmployeePositions($this->db))->verification($employee,$date) : null;
        if ($position===null) {
            if ($date!==null && !$existing) {
                $casual = $this->balanceAt($employee,$grade,'casual',$year,$date)['entitlement'];
                $this->db->prepare('INSERT INTO employee_leave_years(user_id,leave_year,opening_casual)
                    VALUES (?,?,?) ON DUPLICATE KEY UPDATE user_id=employee_leave_years.user_id')
                    ->execute([$employee,$year,$casual]);
            }
            return;
        }
        $terms = [$this->balanceAt($employee,$grade,'annual',$year,$date)['entitlement'],
            $this->balanceAt($employee,$grade,'casual',$year,$date)['entitlement'],
            $position===null?null:json_encode($position,JSON_THROW_ON_ERROR)];
        $insert = $this->db->prepare('INSERT INTO employee_leave_years(user_id,leave_year,opening_annual,opening_casual,opening_position,finalized_at)
            VALUES (?,?,?,?,?,IF(?,CURRENT_TIMESTAMP,NULL)) ON DUPLICATE KEY UPDATE user_id=employee_leave_years.user_id');
        $insert->execute([$employee,$year,...$terms,(int)$finalize]);
        if ($finalize) {
            $update = $this->db->prepare('UPDATE employee_leave_years
                SET opening_annual=?,opening_casual=?,opening_position=?,finalized_at=CURRENT_TIMESTAMP
                WHERE user_id=? AND leave_year=? AND finalized_at IS NULL');
            $update->execute([...$terms,$employee,$year]);
        }
    }

    public function initializeYear(int $year,int $limit): int
    {
        $query = $this->db->prepare("SELECT u.id,u.leave_grade,years.leave_year FROM (
            SELECT id AS user_id,? AS leave_year FROM users WHERE is_active
            UNION SELECT l.user_id,y.leave_year FROM employee_leave_year_days y JOIN employee_leave_requests l ON l.id=y.request_id
            UNION SELECT user_id,YEAR(start_date) FROM staff_leaves
            UNION SELECT user_id,YEAR(end_date) FROM staff_leaves
        ) years JOIN users u ON u.id=years.user_id JOIN roles r ON r.id=u.role_id
        LEFT JOIN employee_leave_years existing ON existing.user_id=years.user_id AND existing.leave_year=years.leave_year
        WHERE r.code NOT IN ('hr_manager','hr_officer','internal_control')
            AND (existing.user_id IS NULL OR (years.leave_year<=? AND existing.finalized_at IS NULL))
        ORDER BY (years.leave_year=?) DESC,u.id,years.leave_year");
        $query->execute([$year,$year,$year]);
        $rows = $query->fetchAll();
        $processed = 0;
        foreach ($rows as $row) {
            $date = $this->openingDate((int)$row['id'],(int)$row['leave_year']);
            if ($date===null || !(new EmployeePositions($this->db))->verification((int)$row['id'],$date)) {
                continue;
            }
            $this->openYear((int)$row['id'],$row['leave_grade'],(int)$row['leave_year'],$year);
            if (++$processed >= max(1,min(100,$limit))) {
                break;
            }
        }
        return $processed;
    }

    public function balance(int $employee, string $grade, array $policy, int $year, int $except = 0): array
    {
        $limit = $policy[$grade . '_days'];
        $query = $this->db->prepare("SELECT
            COALESCE(SUM(CASE WHEN l.stage='processed' THEN y.workdays ELSE 0 END),0) AS taken,
            COALESCE(SUM(CASE WHEN l.stage NOT IN ('processed','rejected','cancelled') THEN y.workdays ELSE 0 END),0) AS pending
            FROM employee_leave_year_days y JOIN employee_leave_requests l ON l.id=y.request_id
            WHERE l.user_id=? AND l.type_code=? AND l.consumes_balance AND y.leave_year=? AND l.id<>?");
        $query->execute([$employee, $policy['code'], $year, $except]);
        $totals = $query->fetch();
        $taken = (int) $totals['taken'];
        $pending = (int) $totals['pending'];

        if (in_array($policy['code'], ['annual','casual'], true)) {
            $first = "$year-01-01";
            $last = "$year-12-31";
            $legacy = $this->db->prepare("SELECT l.start_date,l.end_date,u.department_id FROM staff_leaves l
                JOIN users u ON u.id=l.user_id LEFT JOIN employee_leave_requests request ON request.approved_leave_id=l.id
                WHERE l.user_id=? AND l.leave_type=? AND l.status='approved' AND l.start_date<=? AND l.end_date>=? AND request.id IS NULL");
            $legacy->execute([$employee,$policy['code'],$last,$first]);
            $covered = [];
            foreach ($legacy->fetchAll() as $row) {
                for ($day = new DateTimeImmutable(max($first,$row['start_date'])); $day->format('Y-m-d') <= min($last,$row['end_date']);
                    $day = $day->modify('+1 day')) {
                    $date = $day->format('Y-m-d');
                    $covered[$date] = (int) $row['department_id'];
                }
            }
            if ($covered !== []) {
                $holidays = $this->db->prepare('SELECT holiday_date FROM work_holidays WHERE department_scope IN (0,?) AND holiday_date BETWEEN ? AND ?');
                $holidays->execute([reset($covered),$first,$last]);
                $holidayDates = array_fill_keys($holidays->fetchAll(PDO::FETCH_COLUMN), true);
                foreach (array_keys($covered) as $date) {
                    if ((int) (new DateTimeImmutable($date))->format('N') <= 5 && !isset($holidayDates[$date])) {
                        $taken++;
                    }
                }
            }
        }
        $entitlement = $limit === null ? null : (int) $limit;
        $remaining = $entitlement === null ? null : (($policy['overdraw_days'] ?? 0)>0 ? $entitlement-$taken-$pending : max(0,$entitlement-$taken-$pending));
        $requestable = $entitlement===null ? null : max(0,$entitlement-$taken-$pending+(int)($policy['overdraw_days'] ?? 0));
        return compact('entitlement','taken','pending','remaining','requestable');
    }

    public static function monthLimit(string $start, int $months): string
    {
        $date = new DateTimeImmutable($start);
        $target = $date->modify('first day of this month')->modify("+$months months");
        $day = (int) $date->format('j');
        if ($day > (int) $target->format('t')) {
            return $target->modify('last day of this month')->format('Y-m-d');
        }
        return $target->modify('+' . ($day - 1) . ' days')->modify('-1 day')->format('Y-m-d');
    }
}
