<?php
declare(strict_types=1);

namespace Dtrms\Services;

final class AnnualAllowanceRegister
{
    public function __construct(private EmployeeLeave $leave)
    {
    }

    public function rows(int $year, int $department, int $employee, string $location, string $status): array
    {
        $applications = $this->leave->query("SELECT l.*, u.staff_id, d.name AS department,
            (SELECT MAX(h.acted_at) FROM employee_leave_history h WHERE h.request_id=l.id
                AND h.revision=l.revision AND h.stage='final' AND h.action='approve') AS completed
            FROM employee_leave_requests l JOIN users u ON u.id=l.user_id
            JOIN departments d ON d.id=l.department_id
            WHERE l.type_code='annual' AND COALESCE(l.allowance_year,YEAR(l.start_date))=?
                AND (l.stage NOT IN ('rejected','cancelled') OR l.payment_status='paid')
            ORDER BY l.id", [$year])->fetchAll();
        $finance = $this->leave->query('SELECT a.*, u.name AS recorder FROM employee_annual_allowances a
            LEFT JOIN users u ON u.id=a.recorded_by WHERE a.leave_year=?', [$year])->fetchAll();
        $ledger = array_column($finance,null,'user_id');
        $groups = [];
        foreach ($applications as $application) {
            $groups[$application['user_id']][] = $application;
        }
        $rows = [];
        foreach ($groups as $user => $group) {
            if ($employee && $employee !== (int)$user) {
                continue;
            }
            $payment = $ledger[$user] ?? null;
            $approved = array_values(array_filter($group, static fn(array $a): bool => $a['stage']==='processed'));
            $record = $approved[0] ?? $group[0];
            $legacyPaid = array_values(array_filter($group, static fn(array $a): bool => $a['payment_status']==='paid'));
            $byId = array_column($group,null,'id');
            $designated = $byId[$payment['request_id'] ?? 0] ?? null;
            $record = $legacyPaid[0] ?? $designated ?? $record;
            $support = $approved ?: $group;
            $locations = array_values(array_unique(array_filter(array_column($support,'location'),'strlen')));
            sort($locations);
            if (($department && !in_array($department,array_map('intval',array_column($support,'department_id')),true))
                || ($location!=='' && !in_array($location,$locations,true))) {
                continue;
            }
            $amount = null;
            $reason = 'Annual leave approval or HR final processing is incomplete.';
            $state = 'ineligible';
            $paid = ($payment['status'] ?? null)==='paid' || $legacyPaid!==[];
            if ($paid) {
                $state = 'paid';
                $amount = ($payment['status'] ?? null)==='paid' ? $payment['amount'] : $record['allowance_amount'];
                $reason = count($legacyPaid)>1 || (isset($legacyPaid[0]) && ($payment['status'] ?? null)==='paid'
                    && (int)$legacyPaid[0]['id']!==(int)$payment['request_id']) ? 'Conflicting historical entries require review.' : '';
            } elseif ($approved) {
                $terms = json_decode($payment['position_terms'] ?? 'null',true,16,JSON_THROW_ON_ERROR);
                $snapshot = json_decode($record['position_snapshot'] ?? 'null',true,16,JSON_THROW_ON_ERROR);
                $classification = $this->leave->classification((int)$user,$year,$record['start_date']);
                $verified = $classification !== null;
                $approvedAmount = isset($snapshot['verification_id']) ? ($snapshot['allowance_amount'] ?? null)
                    : ($classification['allowance_amount'] ?? null);
                if (!$verified) {
                    $reason = 'Pending HR Classification — Allowance not established.';
                } elseif (!$designated || $designated['stage']!=='processed' || !$designated['allowance']
                    || !isset($terms['verification_id']) || $payment['amount']===null
                    || $payment['amount']!==$approvedAmount) {
                    $reason = 'The designated application needs verified allowance terms or financial review.';
                } else {
                    $state = 'unpaid';
                    $amount = $payment['amount'];
                    $reason = '';
                }
            }
            if ($status==='combined' ? $state==='ineligible' : ($status!=='' && $state!==$status)) {
                continue;
            }
            $rows[] = [
                'id'=>(int)$record['id'],'staff_id'=>$record['staff_id'],'name'=>$record['employee_name'],
                'department'=>$record['department'],'position'=>$record['employee_position'],'location'=>implode(', ',$locations),
                'year'=>$year,'count'=>count($approved),'days'=>array_sum(array_column($approved,'working_days')),
                'amount'=>$amount,'status'=>$state,'reason'=>$reason,'completed'=>max(array_column($support,'completed')),
                'payment_date'=>$paid ? ($payment['payment_date'] ?? $record['payment_date']) : null,
                'reference'=>$paid ? ($payment['payment_reference'] ?? $record['payment_reference']) : null,
                'remarks'=>$paid ? ($payment['remarks'] ?? null) : null,
                'recorder'=>$paid ? ($payment['recorder'] ?? null) : null,
                'applications'=>array_column($support,'id'),
            ];
        }
        usort($rows,static fn(array $a,array $b): int => [$a['name'],$a['staff_id']] <=> [$b['name'],$b['staff_id']]);
        return $rows;
    }

    public static function totals(array $rows): array
    {
        $paid = 0;
        $unpaid = 0;
        foreach ($rows as $row) {
            $cents = (int)str_replace('.','',$row['amount'] ?? '0.00');
            if ($row['status']==='paid') {
                $paid += $cents;
            } elseif ($row['status']==='unpaid') {
                $unpaid += $cents;
            }
        }
        $decimal = static fn(int $cents): string => sprintf('%d.%02d',intdiv($cents,100),$cents%100);
        return ['Employees'=>count($rows),'Approved allowance'=>$decimal($paid+$unpaid),
            'Paid amount'=>$decimal($paid),'Outstanding amount'=>$decimal($unpaid)];
    }
}
