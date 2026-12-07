<?php
declare(strict_types=1);

namespace Dtrms\Services;

use DateTimeImmutable;
use DomainException;
use Dtrms\Core\Database;
use Dtrms\Middleware\Access;
use Dtrms\Models\Notifications;
use Dtrms\Models\EmployeePositions;
use Dtrms\Models\UserAccount;
use PDO;
use PDOStatement;
use Throwable;

final class EmployeeLeave
{
    public const HR = 'employee_leave_hr';
    public const CONTROL = 'employee_leave_control';
    public const PAYMENT = 'employee_leave_payment';
    public const STAGES = [
        'supervisor'=>'Supervisor approval', 'hod'=>'HOD approval', 'hr'=>'HR approval',
        'control'=>'Internal Control checking', 'final'=>'HR final processing',
        'returned'=>'Returned for correction', 'rejected'=>'Rejected', 'processed'=>'Fully processed', 'cancelled'=>'Cancelled',
    ];

    public function __construct(private PDO $db, private LeaveAttachments $files, private EmployeeLeaveCalendar $calendar)
    {
    }

    public static function office(array $actor): bool
    {
        return in_array($actor['role_code'] ?? '', ['hr_officer','hr_manager','internal_control'],true);
    }

    public function profile(int $id, bool $lock = false): array
    {
        $person = $this->query("SELECT u.id,u.name,u.job_title,u.department_id,u.leave_grade,u.is_active,r.code AS role_code,d.name AS department,
            d.is_active AS department_active,hod.id AS hod_id,
            COALESCE(direct.id,primary_supervisor.id) AS supervisor_id,
            COALESCE(direct.name,primary_supervisor.name) AS supervisor_name,
            (r.code='supervisor' OR EXISTS (SELECT 1 FROM department_supervisors ds
                WHERE ds.supervisor_id=u.id AND ds.ended_at IS NULL)
                OR EXISTS (SELECT 1 FROM supervisor_assignments ds WHERE ds.supervisor_id=u.id AND ds.ended_at IS NULL)) AS supervises,
            (hod.id=u.id OR EXISTS (SELECT 1 FROM departments hd WHERE hd.hod_id=u.id AND hd.is_active)) AS heads_department
            FROM users u JOIN roles r ON r.id=u.role_id
            LEFT JOIN departments d ON d.id=u.department_id
            LEFT JOIN users hod ON hod.id=d.hod_id AND hod.is_active AND hod.department_id=d.id
            LEFT JOIN supervisor_assignments a ON a.current_staff_id=u.id
            LEFT JOIN users direct ON direct.id=a.supervisor_id AND direct.is_active
            LEFT JOIN department_supervisors p ON p.active_primary=d.id AND a.id IS NULL
            LEFT JOIN users primary_supervisor ON primary_supervisor.id=p.supervisor_id AND primary_supervisor.is_active
            WHERE u.id=?" . ($lock ? ' FOR UPDATE OF u' : ''), [$id])->fetch() ?: [];
        return $person ? $person + ['position'=>(new EmployeePositions($this->db))->forEmployee($id,date('Y-m-d'))] : [];
    }

    public function policies(?string $date=null): array
    {
        $codes = $this->query('SELECT code FROM employee_leave_policies ORDER BY label',[])->fetchAll(PDO::FETCH_COLUMN);
        return array_combine($codes,array_map(fn (string $code): array => $this->policy($code,$date),$codes));
    }

    public function classification(int $employee, int $year, ?string $asOf = null): ?array
    {
        $date = $asOf ?? max("$year-01-01",min(date('Y-m-d'),"$year-12-31"));
        return (new EmployeePositions($this->db))->verification($employee,$date);
    }

    public function balances(array $person, int $year): array
    {
        $date = max("$year-01-01",min(date('Y-m-d'),"$year-12-31"));
        $result = [];
        foreach (['annual','casual'] as $type) {
            $policy = $this->policy($type,$date);
            $result[$policy['label']] = $this->calendar->balanceAt((int)$person['id'],$person['leave_grade'],$type,$year,$date);
        }
        return $result;
    }

    public function annualSummary(int $employee,int $year,string $asOf): array
    {
        $person = $this->profile($employee);
        $date = max("$year-01-01",min($asOf,"$year-12-31"));
        $balance = $this->calendar->balanceAt($employee,$person['leave_grade'],'annual',$year,$date);
        $balance['remaining'] = $balance['entitlement']===null ? null : $balance['entitlement']-$balance['taken']-$balance['pending'];
        $requests = $this->query("SELECT l.id,l.start_date,l.end_date,l.stage,y.workdays FROM employee_leave_year_days y
            JOIN employee_leave_requests l ON l.id=y.request_id WHERE l.user_id=? AND y.leave_year=? AND l.type_code='annual'
            AND l.consumes_balance AND l.stage NOT IN ('rejected','cancelled') ORDER BY l.start_date,l.id",[$employee,$year])->fetchAll();
        $legacy = $this->query("SELECT GREATEST(l.start_date,?) AS start_date,LEAST(l.end_date,?) AS end_date
            FROM staff_leaves l LEFT JOIN employee_leave_requests request ON request.approved_leave_id=l.id
            WHERE l.user_id=? AND l.leave_type='annual' AND l.status='approved' AND l.start_date<=? AND l.end_date>=?
            AND request.id IS NULL ORDER BY l.start_date,l.id",["$year-01-01","$year-12-31",$employee,"$year-12-31","$year-01-01"])->fetchAll();
        return compact('year','balance','requests','legacy');
    }

    public function preview(int $id, string $start, string $end, string $type): array
    {
        $person = $this->profile($id);
        if (self::office($person)) {
            throw new DomainException('Office accounts cannot apply for personal leave.',403);
        }
        if (!DailyReporting::validDate($start) || !DailyReporting::validDate($end)) {
            throw new DomainException('Choose valid leave dates.');
        }
        $policy = $this->policy($type,$start);
        $position = (new EmployeePositions($this->db))->verification($id,$start);
        if (self::requiresClassification($policy) && $position===null) {
            throw new DomainException('Pending HR Classification.',409);
        }
        $person['leave_grade'] = $position['grade'] ?? $this->calendar->gradeAt($id,$person['leave_grade'],$start);
        self::checkGrade($person,$policy);
        [$days] = $this->terms($start,$end,(int)$person['department_id'],$policy);
        if ($type==='annual') {
            foreach (array_keys($days) as $year) {
                if (!(new EmployeePositions($this->db))->verification($id,max($start,"$year-01-01"))) {
                    throw new DomainException('Pending HR Classification for the applicable leave year.',409);
                }
            }
        }
        return ['days'=>array_sum($days),'years'=>$days,'calendar_days'=>(new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days+1,
            'document_required'=>(bool)$policy['document_required']];
    }

    public function own(int $user, int $page): array
    {
        return $this->query("SELECT l.*,CASE WHEN finance.request_id=l.id THEN finance.status
            WHEN finance.request_id IS NOT NULL THEN 'covered' END AS register_status
            FROM employee_leave_requests l LEFT JOIN employee_annual_allowances finance ON l.type_code='annual' AND l.allowance
                AND l.stage='processed' AND finance.user_id=l.user_id
                AND finance.leave_year=COALESCE(l.allowance_year,YEAR(l.start_date))
            WHERE l.user_id=? ORDER BY l.id DESC LIMIT 25 OFFSET " . (($page-1)*25),[$user])->fetchAll();
    }

    public function find(int $id): ?array
    {
        return $this->query('SELECT l.*,d.name AS department,employee.staff_id,supervisor.name AS direct_supervisor,
            COALESCE((SELECT u.name FROM department_supervisors a JOIN users u ON u.id=a.supervisor_id
                WHERE a.department_id=l.department_id AND a.assignment_role=\'primary\' AND a.ended_at IS NULL),supervisor.name) AS primary_supervisor,
            (SELECT GROUP_CONCAT(u.name ORDER BY u.name SEPARATOR \', \') FROM department_supervisors a JOIN users u ON u.id=a.supervisor_id
                WHERE a.department_id=l.department_id AND a.assignment_role=\'backup\' AND a.ended_at IS NULL) AS backup_supervisors,
            COALESCE(l.type_label,p.label) AS label,payer.name AS payer,finance.request_id AS finance_request,
            finance.amount AS finance_amount,finance.payment_reference AS finance_reference,finance.remarks AS finance_remarks,
            (SELECT paid.id FROM employee_leave_requests paid WHERE paid.user_id=l.user_id AND paid.id<>l.id AND paid.type_code=\'annual\'
                AND paid.payment_status=\'paid\' AND COALESCE(paid.allowance_year,YEAR(paid.start_date))=COALESCE(l.allowance_year,YEAR(l.start_date))
                ORDER BY paid.id LIMIT 1) AS allowance_paid_elsewhere
            FROM employee_leave_requests l JOIN departments d ON d.id=l.department_id JOIN employee_leave_policies p ON p.code=l.type_code
            JOIN users employee ON employee.id=l.user_id LEFT JOIN users supervisor ON supervisor.id=l.supervisor_id
            LEFT JOIN users payer ON payer.id=l.payment_updated_by
            LEFT JOIN employee_annual_allowances finance ON l.type_code=\'annual\' AND finance.user_id=l.user_id
                AND finance.leave_year=COALESCE(l.allowance_year,YEAR(l.start_date)) WHERE l.id=?',[$id])->fetch() ?: null;
    }

    public function history(int $id): array
    {
        return $this->query('SELECT h.*,u.name AS actor FROM employee_leave_history h JOIN users u ON u.id=h.actor_id
            WHERE h.request_id=? ORDER BY h.id',[$id])->fetchAll();
    }

    public function mayView(array $actor, array $request): bool
    {
        $id = (int)$actor['id'];
        return ($id === (int)$request['user_id'] && !self::office($actor)) || Access::permits($actor,self::HR) || Access::permits($actor,self::PAYMENT)
            || $id === (int)$request['supervisor_id'] || $id === (int)$request['hod_id']
            || Access::permits($actor,self::CONTROL)
            || $this->supervisesRequest($id,$request);
    }

    public function mayDownload(array $actor,array $request): bool
    {
        $id = (int)$actor['id'];
        return ($id===(int)$request['user_id'] && !self::office($actor))
            || Access::permits($actor,self::HR) || Access::permits($actor,self::PAYMENT)
            || $id===(int)$request['supervisor_id'] || $id===(int)$request['hod_id']
            || (Access::permits($actor,self::CONTROL) && $request['type_code']==='annual'
                && ($request['stage']==='control' || $this->query("SELECT 1 FROM employee_leave_history
                    WHERE request_id=? AND stage='control' LIMIT 1",[$request['id']])->fetchColumn()));
    }

    private function supervisesRequest(int $id,array $request): bool
    {
        return (bool)$this->query('SELECT 1 FROM effective_staff_supervisors scope
            JOIN users u ON u.id=scope.staff_id WHERE scope.staff_id=? AND scope.supervisor_id=? AND u.department_id=?',
            [$request['user_id'],$id,$request['department_id']])->fetchColumn();
    }

    public function mayAct(array $actor, array $request): bool
    {
        $id = (int)$actor['id'];
        if ($id === (int)$request['user_id']) {
            return false;
        }
        return match ($request['stage']) {
            'supervisor'=>(int)$request['supervisor_id']===$id && (int)$this->profile((int)$request['user_id'],$this->db->inTransaction())['supervisor_id']===$id,
            'hod'=>(int)$request['hod_id']===$id && (int)$this->profile((int)$request['user_id'],$this->db->inTransaction())['hod_id']===$id,
            'hr'=>Access::permits($actor,self::HR),
            'final'=>$request['type_code']==='annual' && Access::permits($actor,self::HR),
            'control'=>$request['type_code']==='annual' && Access::permits($actor,self::CONTROL),
            default=>false,
        };
    }

    public function submit(array $actor, array $input, ?array $attachment, int $id = 0): int
    {
        if (self::office($actor)) {
            throw new DomainException('Office accounts cannot apply for personal leave.',403);
        }
        $user = (int)$actor['id'];
        $type = self::text($input['type'] ?? null,32,'leave type');
        $start = self::text($input['start_date'] ?? null,10,'start date');
        $end = self::text($input['end_date'] ?? null,10,'end date');
        $location = self::text($input['location'] ?? null,200,'location');
        $contact = self::text($input['contact'] ?? null,50,'contact number');
        if (!preg_match('/\A[+0-9() .-]{5,50}\z/', $contact) || !preg_match('/[0-9]/',$contact)) {
            throw new DomainException('Enter a valid contact number.');
        }
        $additional = self::text($input['additional'] ?? '',2000,'additional information',false);
        if (($input['confirmed'] ?? null) !== '1') {
            throw new DomainException('Confirm that you reviewed the request before submitting.');
        }

        $file = $this->files->store($attachment);
        try {
            return Database::transaction($this->db,function () use ($user,$type,$start,$end,$location,$contact,$additional,$file,$id,$input): int {
                $person = $this->profile($user,true);
                if (self::office($person)) {
                    throw new DomainException('Office accounts cannot apply for personal leave.',403);
                }
                if (empty($person['is_active'])) {
                    throw new DomainException('This account cannot submit leave.',403);
                }
                $previous = $id ? $this->locked($id,$input['version'] ?? null,$user) : null;
                if ($previous && $previous['stage'] !== 'returned') {
                    throw new DomainException('Only returned requests can be corrected.',409);
                }
                if (!DailyReporting::validDate($start) || !DailyReporting::validDate($end)) {
                    throw new DomainException('Choose valid leave dates.');
                }
                $policy = $this->policy($type,$start);
                $position = (new EmployeePositions($this->db))->verification($user,$start);
                $person['job_title'] = $position['name'] ?? $person['job_title'];
                $fallbackGrade = $person['leave_grade'];
                $person['leave_grade'] = $position['grade'] ?? $this->calendar->gradeAt($user,$fallbackGrade,$start);
                $issued = $previous && $previous['type_code']===$type && $previous['start_date']===$start && $previous['end_date']===$end
                    && $previous['position_snapshot']!==null
                    ? json_decode($previous['position_snapshot'],true,16,JSON_THROW_ON_ERROR) : null;
                if (self::requiresClassification($policy) && !isset($issued['verification_id']) && $position===null) {
                    throw new DomainException('Pending HR Classification.',409);
                }
                if (!isset($issued['verification_id']) && $position!==null) {
                    $issued = null;
                }
                $issued ??= $position === null ? null : array_intersect_key($position,array_flip([
                    'position_id','name','grade','annual_days','allowance_amount','effective_from','position_version_from','position_assigned_from',
                ]));
                if ($issued!==null) {
                    $issued['verification_id'] ??= $position['id'] ?? null;
                    $person['leave_grade'] = $issued['grade'];
                    $issued['leave_policy_effective_from'] ??= $policy['effective_from'];
                }
                if (!$person['department_active']) {
                    throw new DomainException('Ask HR to assign you to an active department before applying for leave.',428);
                }
                self::checkGrade($person,$policy);
                [$stages,$supervisor,$hod] = $this->route($person,$policy);
                [$years,$total] = $this->terms($start,$end,(int)$person['department_id'],$policy);
                $currentFile = $file ?? $previous['attachment_path'] ?? null;
                if ($policy['document_required'] && $currentFile === null) {
                    throw new DomainException('Attach the supporting document required for this leave type.');
                }
                $this->checkOverlap($user,$start,$end,$id);
                $beforeDays = $previous ? $this->ledgerDays($id) : [];
                if ($previous) {
                    $this->baselineLedger($previous,$beforeDays);
                }
                if ($policy['consumes_balance']) {
                    foreach ($years as $year=>$days) {
                        $available = $this->calendar->balanceAt($user,$fallbackGrade,$type,$year,max($start,"$year-01-01"),$id,
                            $year===(int)substr($start,0,4)?$issued:null)['requestable'];
                        if ($type==='annual' && $available===null) {
                            throw new DomainException('Pending HR Classification for the applicable leave year.',409);
                        }
                        if ($days > $available) {
                            throw new DomainException($available===0 && $type==='annual'
                                ? 'You have used all your available annual leave days. Your remaining annual leave balance is 0 days.'
                                : "Only $available {$policy['label']} days are available in $year.");
                        }
                    }
                }
                $workflow = json_encode($stages,JSON_THROW_ON_ERROR);
                $previousStages = $previous ? json_decode($previous['stages'],true,16,JSON_THROW_ON_ERROR) : [];
                if ($type!=='annual') {
                    $previousStages = array_values(array_diff($previousStages,['control','final']));
                }
                $resume = $previous && $previous['type_code']===$type && $previous['start_date']===$start && $previous['end_date']===$end
                    && (int)$previous['working_days']===$total && (bool)$previous['consumes_balance']===(bool)$policy['consumes_balance']
                    && (bool)$previous['allowance']===(bool)$policy['allowance']
                    && (int)$previous['department_id']===(int)$person['department_id'] && (int)$previous['supervisor_id']===(int)$supervisor
                    && (int)$previous['hod_id']===(int)$hod && $previousStages===$stages;
                $stage = $resume ? (in_array($previous['return_stage'],$stages,true)?$previous['return_stage']:'hr') : $stages[0];
                $allowance = $type==='annual' && $policy['allowance'];
                $values = [$person['department_id'],$person['name'],$issued['name'] ?? $person['job_title'],$person['supervisor_name'],$supervisor,$hod,
                    $workflow,$stage,$type,$start,$end,$total,(int)$policy['consumes_balance'],(int)$policy['allowance'],
                    $location,$contact,$previous['reason'] ?? '',$additional ?: null,$currentFile,
                    $issued===null?null:json_encode($issued,JSON_THROW_ON_ERROR),
                    $allowance ? ($issued['allowance_amount'] ?? null) : null,$allowance?(int)substr($start,0,4):null,$policy['label']];
                $fields = 'department_id,employee_name,employee_position,supervisor_name,supervisor_id,hod_id,stages,stage,type_code,
                    start_date,end_date,working_days,consumes_balance,allowance,location,contact,reason,additional,attachment_path,
                    position_snapshot,allowance_amount,allowance_year,type_label';
                if ($previous) {
                    $sets = implode('=?,',array_map('trim',explode(',',$fields))) . '=?';
                    $this->query("UPDATE employee_leave_requests SET $sets, return_stage=NULL,version=version+1,revision=revision+1 WHERE id=?",[...$values,$id]);
                    $this->query('DELETE FROM employee_leave_year_days WHERE request_id=?',[$id]);
                } else {
                    $marks = implode(',',array_fill(0,count($values)+1,'?'));
                    $this->query("INSERT INTO employee_leave_requests (user_id,$fields) VALUES ($marks)",[$user,...$values]);
                    $id = (int)$this->db->lastInsertId();
                }
                foreach ($years as $year=>$days) {
                    $this->calendar->openYear($user,$fallbackGrade,$year);
                    $this->query('INSERT INTO employee_leave_year_days(request_id,leave_year,workdays) VALUES (?,?,?)',[$id,$year,$days]);
                }
                $request = $this->find($id);
                $snapshot = ['policy_effective_from'=>$policy['effective_from']] + array_intersect_key($request,array_flip(['type_code','start_date','end_date','working_days','location','contact',
                    'reason','additional','attachment_path','stages','department_id','supervisor_id','hod_id','position_snapshot','allowance_amount','allowance_year','type_label']));
                $event = $this->record($request,$user,'submission',$previous ? ($resume ? 'resubmitted' : 'restarted') : 'submitted',null,$snapshot);
                $this->ledger($event,$request,$beforeDays,$previous,$this->ledgerDays($id));
                $this->notify($request);
                return $id;
            });
        } catch (Throwable $error) {
            $this->files->discard($file);
            if ($error instanceof DomainException && $error->getCode()===428) {
                $this->notifyConfiguration($user);
                throw new DomainException($error->getMessage(),422,$error);
            }
            throw $error;
        }
    }

    public function decide(int $id, array $actor, array $input): void
    {
        $decision = $input['decision'] ?? '';
        if (!in_array($decision,['approve','reject','return','cancel','paid','outstanding','adjust','reroute'],true)) {
            throw new DomainException('Choose a valid action.');
        }
        $by = (int)$actor['id'];
        Database::transaction($this->db,function () use ($id,$actor,$input,$decision,$by): void {
            $request = $this->locked($id,$input['version'] ?? null);
            if (!$this->mayView($actor,$request)) {
                throw new DomainException('Leave request unavailable.',404);
            }
            $stage = $request['stage'];
            $owner = (int)$request['user_id'];
            $comments = self::text($input['comments'] ?? '',2000,'comments',in_array($decision,['reject','return','cancel','reroute'],true)
                || ($stage==='control' && $decision==='approve'));
            $legacyCompletion = $decision==='reroute' && $request['type_code']!=='annual' && in_array($stage,['control','final'],true)
                && !$request['approved_leave_id']
                && $by!==$owner && Access::permits($actor,'hr_manage_organization','hr_manager') && Access::permits($actor,self::HR)
                && $this->query("SELECT 1 FROM employee_leave_history WHERE request_id=? AND revision=? AND stage='hr' AND action='approve' LIMIT 1",
                    [$id,$request['revision']])->fetchColumn();
            if ($decision==='reroute' && !$legacyCompletion) {
                $this->reroute($request,$actor,$comments);
                return;
            }
            if (in_array($decision,['paid','outstanding','adjust'],true)) {
                $this->payment($request,$actor,$decision,$input,$comments);
                return;
            }
            if ($legacyCompletion) {
                $next = 'processed';
                $decision = 'route_corrected';
            } elseif ($decision==='cancel') {
                if (!(($by===$owner && !self::office($actor) && !in_array($stage,['processed','rejected','cancelled'],true))
                    || ($by!==$owner && Access::permits($actor,self::HR) && $stage==='processed' && $request['payment_status']!=='paid'))) {
                    throw new DomainException('This request cannot be cancelled by your account.',403);
                }
                $next = 'cancelled';
            } else {
                if (!$this->mayAct($actor,$request) || ($stage==='control' && $decision==='reject')) {
                    throw new DomainException('This action is unavailable at your approval stage.',403);
                }
                $stages = json_decode($request['stages'],true,16,JSON_THROW_ON_ERROR);
                $position = array_search($stage,$stages,true);
                if ($position===false) {
                    throw new \LogicException('Invalid leave workflow stage.');
                }
                if ($request['type_code']==='annual' && $decision==='approve' && $stage==='control'
                    && !$this->query("SELECT 1 FROM employee_leave_history WHERE request_id=?
                        AND stage='hr' AND action='approve'
                        AND request_version>(SELECT COALESCE(MAX(request_version),0) FROM employee_leave_history
                            WHERE request_id=? AND action='restarted') LIMIT 1",[$id,$id])->fetchColumn()) {
                    throw new DomainException('HR must approve before Internal Control can review annual leave.',409);
                }
                if ($request['type_code']==='annual' && $decision==='approve' && $stage==='final'
                    && !$this->query("SELECT 1 FROM employee_leave_history WHERE request_id=? AND stage='control' AND action='approve'
                        AND request_version>(SELECT COALESCE(MAX(request_version),0) FROM employee_leave_history
                            WHERE request_id=? AND action='restarted') LIMIT 1",[$id,$id])->fetchColumn()) {
                    throw new DomainException('Internal Control must approve before annual leave can be finalized.',409);
                }
                $next = match ($decision) {
                    'approve'=>match (true) {
                        $stage==='hr' && $request['type_code']!=='annual'=>'processed',
                        $stage==='hr'=>'control',
                        $stage==='control'=>'final',
                        default=>$stages[$position+1] ?? 'processed',
                    },
                    'reject'=>'rejected',
                    'return'=>$stage==='control' ? 'hr' : 'returned',
                };
            }
            if (in_array($next,['supervisor','hod','hr','control','final'],true)) {
                if ($next==='hod' && (int)$this->profile($owner,true)['hod_id']!==(int)$request['hod_id']) {
                    throw new DomainException('The assigned HOD has changed. Ask HR to review the routing before continuing.',409);
                }
                $permission = $next==='control' ? self::CONTROL : self::HR;
                if (in_array($next,['hr','control','final'],true) && !$this->recipients($permission,$owner)) {
                    throw new DomainException('No eligible reviewer is active for the next stage. Ask HR to review the routing.',409);
                }
            }
            $days = $this->ledgerDays($id);
            $this->baselineLedger($request,$days);
            $approved = $request['approved_leave_id'];
            if ($next==='processed' || ($next==='cancelled' && $approved)) {
                $now = new DateTimeImmutable();
                $weekly = new WeeklyResults($this->db);
                $weekly->refresh($owner,$request['start_date'],$request['end_date'],$now,$by,"Before employee leave change #$id.",false);
                if ($next==='processed') {
                    $this->checkOverlap($owner,$request['start_date'],$request['end_date'],$id);
                    if ($request['consumes_balance']) {
                        $grade = $this->profile($owner,true)['leave_grade'];
                        $issued = $request['position_snapshot']===null ? null
                            : json_decode($request['position_snapshot'],true,16,JSON_THROW_ON_ERROR);
                        foreach ($this->query('SELECT leave_year,workdays FROM employee_leave_year_days WHERE request_id=?',[$id])->fetchAll() as $year) {
                            $available = $this->calendar->balanceAt($owner,$grade,$request['type_code'],(int)$year['leave_year'],
                                max($request['start_date'],$year['leave_year'] . '-01-01'),$id,
                                (int)$year['leave_year']===(int)substr($request['start_date'],0,4)?$issued:null)['requestable'];
                            if ($request['type_code']==='annual' && $available===null) {
                                throw new DomainException('Pending HR Classification. Verify the annual terms before finalizing.',409);
                            }
                            if ($available !== null && (int)$year['workdays'] > $available) {
                                throw new DomainException('The current entitlement no longer covers this request. Review the balance before finalizing.',409);
                            }
                        }
                    }
                    $this->query("INSERT INTO staff_leaves(user_id,leave_type,start_date,end_date,reason,status,approved_by,approved_at,created_by)
                        VALUES (?,?,?,?,?,'approved',?,CURRENT_TIMESTAMP,?)",[$owner,$request['type_code']==='maternity'?'parental':$request['type_code'],
                        $request['start_date'],$request['end_date'],$request['reason'],$by,$owner]);
                    $approved = (int)$this->db->lastInsertId();
                } else {
                    $this->query("UPDATE staff_leaves SET status='cancelled',decision_note=?,lock_version=lock_version+1 WHERE id=?",[$comments,$approved]);
                }
                $weekly->refresh($owner,$request['start_date'],$request['end_date'],$now,$by,"Employee leave $next #$id.");
            }
            $this->query("UPDATE employee_leave_requests SET stage=?,return_stage=?,approved_leave_id=?,
                payment_status=IF(?='processed' AND allowance,'outstanding',payment_status),version=version+1 WHERE id=?",
                [$next,$next==='returned'?$stage:null,$approved,$next,$id]);
            $routeChange = null;
            if (($stage==='hr' && $decision==='approve') || $legacyCompletion) {
                $old = json_decode($request['stages'],true,16,JSON_THROW_ON_ERROR);
                $corrected = array_values(array_diff($old,['control','final']));
                if ($request['type_code']==='annual') {
                    array_push($corrected,'control','final');
                }
                if ($corrected!==$old) {
                    $this->query('UPDATE employee_leave_requests SET stages=? WHERE id=?',[json_encode($corrected,JSON_THROW_ON_ERROR),$id]);
                    $routeChange = ['old_stages'=>$old,'stages'=>$corrected];
                }
            }
            $updated = $this->find($id);
            $event = $this->record($updated,$by,$legacyCompletion?'routing':$stage,$decision,$comments ?: null,$routeChange);
            $this->ledger($event,$updated,$days,$request,$days);
            if ($next==='processed' && $request['type_code']==='annual' && $request['allowance']) {
                $this->registerAllowance($updated);
            } elseif ($next==='cancelled') {
                $this->query("DELETE FROM employee_annual_allowances WHERE request_id=? AND status='outstanding'",[$id]);
                $other = $this->query("SELECT * FROM employee_leave_requests WHERE user_id=? AND type_code='annual' AND allowance
                    AND stage='processed' AND COALESCE(allowance_year,YEAR(start_date))=? ORDER BY id LIMIT 1",
                    [$owner,$request['allowance_year'] ?? substr($request['start_date'],0,4)])->fetch();
                if ($other) {
                    $this->registerAllowance($other);
                }
            }
            if ($next==='processed') {
                (new LeaveReportConflicts($this->db))->forPeriod($owner,$updated['start_date'],$updated['end_date'],$by,new DateTimeImmutable());
            }
            $this->notify($updated);
        });
    }

    private function reroute(array $request,array $actor,string $reason): void
    {
        $owner = (int)$request['user_id'];
        if ($owner===(int)$actor['id'] || !Access::permits($actor,'hr_manage_organization','hr_manager')
            || !Access::permits($actor,self::HR) || !in_array($request['stage'],['supervisor','hod','hr','control','final'],true)) {
            throw new DomainException('This request is unavailable for rerouting.',403);
        }
        $person = $this->profile($owner,true);
        if (!$person['department_active'] || (int)$person['department_id']!==(int)$request['department_id']) {
            $id = (int)$request['id'];
            $this->query("UPDATE employee_leave_requests SET stage='returned',return_stage=?,version=version+1 WHERE id=?",
                [$request['stage'],$id]);
            $updated = $this->find($id);
            $this->record($updated,(int)$actor['id'],'routing','return',$reason,[
                'previous_department'=>$request['department_id'],'current_department'=>$person['department_id'],
            ]);
            $this->notify($updated);
            return;
        }
        $previousStages = json_decode($request['stages'],true,16,JSON_THROW_ON_ERROR);
        [$stages,$supervisor,$hod] = $this->route($person,['code'=>$request['type_code']]);
        $id = (int)$request['id'];
        $next = in_array($request['stage'],$stages,true) ? $request['stage'] : 'hr';
        if ($stages===$previousStages && (int)$supervisor===(int)$request['supervisor_id'] && (int)$hod===(int)$request['hod_id']) {
            throw new DomainException('The pending routing already matches the current rules and reporting hierarchy.',409);
        }
        $this->query('UPDATE employee_leave_requests SET stages=?,stage=?,supervisor_id=?,supervisor_name=?,hod_id=?,
            version=version+1 WHERE id=?',[json_encode($stages,JSON_THROW_ON_ERROR),$next,$supervisor,$person['supervisor_name'],$hod,$id]);
        $updated = $this->find($id);
        $this->record($updated,(int)$actor['id'],'routing','rerouted',$reason,[
            'previous_stages'=>$previousStages,'stages'=>$stages,'previous_supervisor'=>$request['supervisor_id'],
            'previous_hod'=>$request['hod_id'],'supervisor'=>$supervisor,'hod'=>$hod,
        ]);
        $this->notify($updated);
    }

    private function notifyConfiguration(int $user): void
    {
        Database::transaction($this->db,function () use ($user): void {
            $person = $this->profile($user);
            $message = 'Leave routing requires attention for ' . ($person['name'] ?? 'employee #' . $user)
                . '. A reviewer or department is missing. Review the organizational assignments.';
            $notices = new Notifications($this->db);
            foreach ($this->recipients(self::HR,$user) as $recipient) {
                $notices->publish((int)$recipient,'leave_configuration',null,$user . ':' . date('Y-m-d'),message:$message);
            }
        });
    }

    private function registerAllowance(array $request): void
    {
        $snapshot = $request['position_snapshot']===null ? null : json_decode($request['position_snapshot'],true,16,JSON_THROW_ON_ERROR);
        $verified = isset($snapshot['verification_id'])
            && (new EmployeePositions($this->db))->verification((int)$request['user_id'],$request['start_date'])!==null;
        $this->query("INSERT INTO employee_annual_allowances(user_id,leave_year,request_id,amount,position_terms,status)
            VALUES (?,?,?,?,?,'outstanding') ON DUPLICATE KEY UPDATE user_id=employee_annual_allowances.user_id",
            [$request['user_id'],$request['allowance_year'] ?? substr($request['start_date'],0,4),$request['id'],
                $verified ? $request['allowance_amount'] : null,$request['position_snapshot']]);
    }

    private function payment(array $request,array $actor,string $status,array $input,string $comments): void
    {
        if (!Access::permits($actor,self::PAYMENT) || Access::permits($actor,self::CONTROL)
            || (int)$actor['id']===(int)$request['user_id'] || $request['stage']!=='processed'
            || $request['type_code']!=='annual' || !$request['allowance']) {
            throw new DomainException('This request is unavailable for payment tracking.',403);
        }
        $verification = (new EmployeePositions($this->db))->verification((int)$request['user_id'],$request['start_date']);
        if ($verification===null) {
            throw new DomainException('Pending HR Classification for the applicable allowance date.',409);
        }
        $approvedAmount = $verification['allowance_amount'];
        $snapshot = $request['position_snapshot']===null ? null : json_decode($request['position_snapshot'],true,16,JSON_THROW_ON_ERROR);
        if (isset($snapshot['verification_id'])) {
            $approvedAmount = $snapshot['allowance_amount'];
        }
        $this->registerAllowance($request);
        $year = (int)($request['allowance_year'] ?? substr($request['start_date'],0,4));
        $allowance = $this->query('SELECT * FROM employee_annual_allowances WHERE user_id=? AND leave_year=? FOR UPDATE',
            [$request['user_id'],$year])->fetch();
        if ((int)$allowance['request_id']!==(int)$request['id']) {
            throw new DomainException('Use the designated annual allowance application for this employee and leave year.',409);
        }
        if ($status==='adjust') {
            $amount = $input['amount'] ?? null;
            if (!is_string($amount) || !preg_match('/\A[0-9]{1,12}(?:\.[0-9]{1,2})?\z/',$amount) || $comments==='') {
                throw new DomainException('Enter an amount and an audit reason for the allowance correction.');
            }
            if ($allowance['status']!=='paid' && self::decimalAmount($amount)!==$approvedAmount) {
                throw new DomainException('The payable amount must match the verified allowance terms.',409);
            }
            if ($allowance['status']==='paid') {
                $effective = EmployeePositions::effectiveDate($input['effective_from'] ?? date('Y-m-d'));
                $reason = self::text($comments,500,'correction reason');
                $latest = $this->query('SELECT effective_from,corrected_amount FROM employee_annual_allowance_corrections
                    WHERE user_id=? AND leave_year=? ORDER BY effective_from DESC,id DESC LIMIT 1',
                    [$request['user_id'],$year])->fetch();
                if ($latest && $effective<$latest['effective_from']) {
                    throw new DomainException('Choose a date on or after the latest correction.',409);
                }
                $previous = $latest['corrected_amount'] ?? $allowance['amount'];
                $this->query('INSERT INTO employee_annual_allowance_corrections
                    (user_id,leave_year,effective_from,previous_amount,corrected_amount,reason,recorded_by) VALUES (?,?,?,?,?,?,?)',
                    [$request['user_id'],$year,$effective,$previous,$amount,$reason,$actor['id']]);
                $this->query('UPDATE employee_leave_requests SET version=version+1 WHERE id=?',[$request['id']]);
                $updated = $this->find((int)$request['id']);
                $this->record($updated,(int)$actor['id'],'payment','corrected',$reason,[
                    'previous_amount'=>$previous,'amount'=>$amount,'year'=>$year,'effective_from'=>$effective,
                    'original_payment_reference'=>$allowance['payment_reference'],
                ]);
                (new Notifications($this->db))->publish((int)$request['user_id'],'leave_update',null,$updated['id'] . ':' . $updated['version'],
                    message:'HR recorded a correction to your annual allowance. The original payment remains on file.',employeeLeave:(int)$request['id']);
                return;
            }
            $terms = isset($snapshot['verification_id']) ? $snapshot : [
                'verification_id'=>$verification['id'],'effective_from'=>$verification['effective_from'],
                'position_id'=>$verification['position_id'],'position_version_from'=>$verification['position_version_from'],
                'position_assigned_from'=>$verification['position_assigned_from'],'grade'=>$verification['grade'],
                'annual_days'=>$verification['annual_days'],'allowance_amount'=>$approvedAmount,
            ];
            $this->query('UPDATE employee_annual_allowances SET amount=?,position_terms=?,remarks=?,recorded_by=? WHERE request_id=?',
                [$amount,json_encode($terms,JSON_THROW_ON_ERROR),$comments,$actor['id'],$request['id']]);
            $this->query('UPDATE employee_leave_requests SET version=version+1 WHERE id=?',[$request['id']]);
            $updated = $this->find((int)$request['id']);
            $this->record($updated,(int)$actor['id'],'payment','adjusted',$comments,[
                'previous_amount'=>$allowance['amount'],'amount'=>$amount,'year'=>$year,'verification_id'=>$terms['verification_id'],
            ]);
            (new Notifications($this->db))->publish((int)$request['user_id'],'leave_update',null,$updated['id'] . ':' . $updated['version'],
                message:'Your annual leave allowance amount was adjusted by HR.',employeeLeave:(int)$request['id']);
            return;
        }
        if ($allowance['status']==='paid') {
            throw new DomainException('This payment is already recorded. Use an audited correction to amend the allowance amount.',409);
        }
        $date = $input['payment_date'] ?? null;
        $reference = self::text($input['payment_reference'] ?? '',250,'payment reference',false);
        if ($status==='paid' && (!is_string($date) || !DailyReporting::validDate($date) || $date>date('Y-m-d'))) {
            throw new DomainException('Enter a valid payment date on or before today.');
        }
        if ($status==='paid' && $reference==='' && $comments==='') {
            throw new DomainException('Enter a payment reference or payment remarks.');
        }
        $registeredTerms = $allowance['position_terms']===null ? null : json_decode($allowance['position_terms'],true,16,JSON_THROW_ON_ERROR);
        if ($status==='paid' && (!isset($registeredTerms['verification_id']) || $allowance['amount']!==$approvedAmount)) {
            throw new DomainException('This application has no approved position allowance amount. Review it with HR before recording payment.',409);
        }
        if ($status==='paid' && $this->query("SELECT id FROM employee_leave_requests WHERE user_id=? AND id<>?
            AND type_code='annual' AND payment_status='paid' AND COALESCE(allowance_year,YEAR(start_date))=? LIMIT 1 FOR UPDATE",
            [$request['user_id'],$request['id'],$request['allowance_year'] ?? substr($request['start_date'],0,4)])->fetchColumn()) {
            throw new DomainException('An annual leave allowance payment is already recorded for this employee and entitlement year.',409);
        }
        $this->query('UPDATE employee_annual_allowances SET status=?,payment_date=?,payment_reference=?,remarks=?,recorded_by=? WHERE request_id=?',
            [$status,$status==='paid'?$date:null,$reference ?: null,$comments ?: null,$actor['id'],$request['id']]);
        $this->query('UPDATE employee_leave_requests SET payment_status=?,payment_date=?,payment_reference=?,payment_updated_by=?,
            version=version+1 WHERE id=?',[$status,$status==='paid'?$date:null,$reference ?: null,$actor['id'],$request['id']]);
        $updated = $this->find((int)$request['id']);
        $this->record($updated,(int)$actor['id'],'payment',$status,$comments ?: null,[
            'previous_status'=>$request['payment_status'],'previous_date'=>$request['payment_date'],'date'=>$updated['payment_date'],
            'allowance_amount'=>$allowance['amount'],'allowance_year'=>$year,'payment_reference'=>$reference,
            'position_terms'=>$allowance['position_terms']===null?null:json_decode($allowance['position_terms'],true,16,JSON_THROW_ON_ERROR),
        ]);
        (new Notifications($this->db))->publish((int)$request['user_id'],'leave_update',null,$updated['id'] . ':' . $updated['version'],
            message: 'The annual leave allowance payment status was updated.',employeeLeave:(int)$request['id']);
    }

    private static function decimalAmount(string $amount): string
    {
        [$whole,$fraction] = array_pad(explode('.',$amount,2),2,'');
        return (ltrim($whole,'0') ?: '0') . '.' . str_pad($fraction,2,'0');
    }

    private function route(array $person,array $policy): array
    {
        $supervisor = (int)$person['supervisor_id'];
        $hod = (int)$person['hod_id'];
        $owner = (int)$person['id'];
        $stages = $person['heads_department'] ? [] : ($person['supervises'] ? ['hod'] : ['supervisor','hod']);
        if (in_array('supervisor',$stages,true) && (!$supervisor || $supervisor===$owner)) {
            throw new DomainException('Ask HR to assign an active direct supervisor before submitting this leave request.',428);
        }
        if (in_array('hod',$stages,true) && (!$hod || $hod===$owner)) {
            throw new DomainException('Ask HR to assign an active department head before submitting this leave request.',428);
        }
        if (!$this->recipients(self::HR,$owner) || (($policy['code']==='annual') && !$this->recipients(self::CONTROL,$owner))) {
            throw new DomainException('Ask HR to configure eligible HR and Internal Control reviewers for this leave request.',428);
        }
        $stages[] = 'hr';
        if ($policy['code']==='annual') {
            $stages[] = 'control';
            $stages[] = 'final';
        }
        return [$stages,in_array('supervisor',$stages,true)?$supervisor:null,in_array('hod',$stages,true)?$hod:null];
    }

    private static function requiresClassification(array $policy): bool
    {
        $eligible = explode(',',$policy['eligible_grades'] ?? 'senior,intermediate,junior');
        return $policy['code']==='annual' || array_diff(array_keys(EmployeeLeaveCalendar::GRADES),$eligible)!==[];
    }

    private static function checkGrade(array $person,array $policy): void
    {
        if (!in_array($person['leave_grade'],explode(',',$policy['eligible_grades'] ?? 'senior,intermediate,junior'),true)) {
            throw new DomainException('This leave type is unavailable for your employee category. Contact HR.');
        }
    }

    private function terms(string $start,string $end,int $department,array $policy): array
    {
        $years = $this->calendar->days($start,$end,$department);
        $today = new DateTimeImmutable('today');
        $filing = $this->policy($policy['code'],$today->format('Y-m-d'));
        if ((isset($filing['max_past_days']) && $start < $today->modify('-' . (int)$filing['max_past_days'] . ' days')->format('Y-m-d'))
            || (isset($filing['max_future_days']) && $start > $today->modify('+' . (int)$filing['max_future_days'] . ' days')->format('Y-m-d'))) {
            throw new DomainException('The start date is outside the permitted application window for this leave type.');
        }
        $days = array_sum($years);
        if (!$days) {
            throw new DomainException('Select a leave period containing at least one working day.');
        }
        if (($policy['max_workdays']!==null && $days>(int)$policy['max_workdays'])
            || ($policy['max_months']!==null && $end>EmployeeLeaveCalendar::monthLimit($start,(int)$policy['max_months']))) {
            throw new DomainException('The request exceeds the maximum duration configured for this leave type.');
        }
        return [$years,$days];
    }

    private function checkOverlap(int $user,string $start,string $end,int $except): void
    {
        $existing = $this->query("SELECT 1 FROM employee_leave_requests WHERE user_id=? AND id<>? AND stage NOT IN ('rejected','cancelled')
            AND start_date<=? AND end_date>=? LIMIT 1 FOR UPDATE",[$user,$except,$end,$start])->fetchColumn();
        $legacy = $this->query("SELECT 1 FROM staff_leaves WHERE user_id=? AND status='approved' AND start_date<=? AND end_date>=? LIMIT 1 FOR UPDATE",
            [$user,$end,$start])->fetchColumn();
        if ($existing || $legacy) {
            throw new DomainException('The selected dates overlap an existing application or approved leave.',409);
        }
    }

    private function locked(int $id,mixed $version,?int $owner = null): array
    {
        $staff = (int)$this->query('SELECT user_id FROM employee_leave_requests WHERE id=?',[$id])->fetchColumn();
        if (!$staff || ($owner!==null && $staff!==$owner)) {
            throw new DomainException('Leave request unavailable.',404);
        }
        $this->query('SELECT id FROM users WHERE id=? FOR UPDATE',[$staff])->fetchColumn();
        $row = $this->query('SELECT * FROM employee_leave_requests WHERE id=? FOR UPDATE',[$id])->fetch();
        if (!is_string($version) || (string)$row['version']!==$version) {
            throw new DomainException('This request changed. Reload it before continuing.',409);
        }
        return $row;
    }

    private function baselineLedger(array $request,array $days): void
    {
        if (!$request['consumes_balance'] || !$days || in_array($request['stage'],['rejected','cancelled'],true)) {
            return;
        }
        $id = (int)$request['id'];
        $tracked = $this->query('SELECT 1 FROM employee_leave_year_transactions t
            JOIN employee_leave_history h ON h.id=t.history_id WHERE h.request_id=? LIMIT 1',[$id])->fetchColumn();
        if ($tracked) {
            return;
        }
        $event = (int)$this->query('SELECT MAX(id) FROM employee_leave_history WHERE request_id=?',[$id])->fetchColumn();
        if ($event) {
            $this->ledger($event,$request,[],null,$days);
        }
    }

    private function ledgerDays(int $id): array
    {
        return $this->query('SELECT leave_year,workdays FROM employee_leave_year_days WHERE request_id=?',[$id])->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function ledger(int $event,array $request,array $before,?array $previous,array $after): void
    {
        $entries = [];
        foreach ([[$previous,$before,-1],[$request,$after,1]] as [$row,$years,$sign]) {
            if (!$row || !$row['consumes_balance'] || in_array($row['stage'],['cancelled','rejected'],true)) {
                continue;
            }
            $index = $row['stage']==='processed'?1:0;
            foreach ($years as $year=>$days) {
                $type = $row['type_code'];
                $entries[$year][$type] ??= [0,0];
                $entries[$year][$type][$index] += $sign*(int)$days;
            }
        }
        foreach ($entries as $year=>$types) {
            foreach ($types as $type=>[$reserved,$approved]) {
                if ($reserved || $approved) {
                    $owner = (int)$request['user_id'];
                    $grade = $this->query('SELECT leave_grade FROM users WHERE id=?',[$owner])->fetchColumn();
                    $this->calendar->openYear($owner,$grade,$year);
                    $this->query('INSERT INTO employee_leave_year_transactions(history_id,user_id,leave_year,leave_type,reserved_delta,approved_delta)
                        VALUES (?,?,?,?,?,?)',[$event,$owner,$year,$type,$reserved,$approved]);
                }
            }
        }
    }

    private function record(array $request,int $by,string $stage,string $action,?string $comments,?array $snapshot=null): int
    {
        $this->query('INSERT INTO employee_leave_history(request_id,revision,request_version,actor_id,stage,action,comments,snapshot,actor_role)
            VALUES (?,?,?,?,?,?,?,?,(SELECT r.code FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?))',[$request['id'],$request['revision'],$request['version'],$by,$stage,$action,$comments,
            $snapshot===null?null:json_encode($snapshot,JSON_THROW_ON_ERROR),$by]);
        $event = (int)$this->db->lastInsertId();
        (new UserAccount($this->db))->audit('employee_leave_' . $action,$by,(int)$request['user_id'],'employee_leave',(int)$request['id'],
            ['stage'=>$stage,'next_stage'=>$request['stage'],'version'=>$request['version']]);
        return $event;
    }

    private function notify(array $request): void
    {
        $id = (int)$request['id'];
        $owner = (int)$request['user_id'];
        $stage = $request['stage'];
        $period = $id . ':' . $request['version'];
        $notices = new Notifications($this->db);
        $message = match ($stage) {
            'control'=>'HR approved your leave request. Internal Control checking is next.',
            'final'=>in_array('control',json_decode($request['stages'],true,16,JSON_THROW_ON_ERROR),true)
                ? 'Internal Control completed its check. HR final processing is next.'
                : 'HR approved your leave request. HR final processing is next.',
            default=>'Leave request status: ' . self::STAGES[$stage] . '.',
        };
        $notices->publish($owner,'leave_update',null,$period,message:$message,employeeLeave:$id);
        $recipients = match ($stage) {
            'supervisor'=>[$request['supervisor_id']], 'hod'=>[$request['hod_id']],
            'hr','final'=>$this->recipients(self::HR,$owner),'control'=>$this->recipients(self::CONTROL,$owner),default=>[],
        };
        foreach ($recipients as $recipient) {
            $notices->publish((int)$recipient,'leave_action',null,$period,message:'Leave request awaiting ' . strtolower(self::STAGES[$stage]) . '.',
                employeeLeave:$id);
        }
    }

    private function recipients(string $permission,int $owner): array
    {
        return $this->query('SELECT u.id FROM users u JOIN role_permissions rp ON rp.role_id=u.role_id
            JOIN permissions p ON p.id=rp.permission_id WHERE u.is_active AND NOT u.must_change_password AND u.id<>? AND p.code=?',[$owner,$permission])->fetchAll(PDO::FETCH_COLUMN);
    }

    public function auditExport(int $actor,string $format,int $count): void
    {
        (new UserAccount($this->db))->audit('employee_leave_exported',$actor,null,'employee_leave',null,['format'=>$format,'rows'=>$count]);
    }

    public function updatePolicy(array $actor,array $input): void
    {
        if (!Access::permits($actor,'hr_manage_organization','hr_manager')) {
            throw new DomainException('You cannot manage leave policy.',403);
        }
        $code = self::text($input['code'] ?? null,32,'leave type');
        $values = [];
        foreach (['senior_days'=>730,'intermediate_days'=>730,'junior_days'=>730,'max_workdays'=>730,'max_months'=>24,
            'max_past_days'=>730,'max_future_days'=>730,'carry_forward_days'=>366,'overdraw_days'=>366] as $key=>$maximum) {
            $raw = $input[$key] ?? '';
            $value = $raw==='' ? null : filter_var($raw,FILTER_VALIDATE_INT,
                ['options'=>['min_range'=>in_array($key,['max_months','max_workdays'],true) ? 1 : 0,'max_range'=>$maximum]]);
            if ($value===false) {
                throw new DomainException('Enter valid entitlement and duration limits.');
            }
            $values[$key] = $value;
        }
        foreach (['consumes_balance','document_required','allowance','prorate'] as $key) {
            $values[$key] = (int)(($input[$key] ?? '')==='1');
        }
        $values['internal_review'] = (int)($code==='annual');
        if (($values['allowance'] && $code!=='annual') || ($values['consumes_balance']
            && in_array(null,array_slice($values,0,3),true))) {
            throw new DomainException('Consuming an entitlement requires all three category limits. Allowance applies only to annual leave.');
        }
        if (($code!=='annual' && ($values['carry_forward_days'] || $values['overdraw_days'] || $values['prorate']))
            || ($code==='maternity' && $values['consumes_balance'])) {
            throw new DomainException('Carry-forward, proration and overdraft are annual-leave rules. Maternity leave has an independent duration.');
        }
        if ($code==='casual' && count(array_unique([$values['senior_days'],$values['intermediate_days'],$values['junior_days']]))!==1) {
            throw new DomainException('Set the same casual entitlement for all employee categories.');
        }
        if (isset($input['label'])) {
            $values['label'] = self::text($input['label'],80,'leave type name');
        }
        $grades = $input['eligible_grades'] ?? [];
        if (!is_array($grades) || $grades===[] || array_filter($grades,static fn ($grade): bool => !is_string($grade) || !isset(EmployeeLeaveCalendar::GRADES[$grade]))) {
            throw new DomainException('Choose eligible employee categories.');
        }
        $values['eligible_grades'] = implode(',',array_intersect(array_keys(EmployeeLeaveCalendar::GRADES),$grades));
        $date = EmployeePositions::effectiveDate($input['effective_from'] ?? date('Y-m-d'));
        Database::transaction($this->db,function () use ($actor,$code,$values,$date): void {
            $old = $this->query('SELECT * FROM employee_leave_policies WHERE code=? FOR UPDATE',[$code])->fetch();
            if (!$old) {
                throw new DomainException('Choose a valid leave type.');
            }
            $last = $this->query('SELECT MAX(effective_from) FROM employee_leave_policy_versions WHERE code=?',[$code])->fetchColumn();
            if ($last && $date<=$last) {
                throw new DomainException('Choose an effective date after the latest policy version.',409);
            }
            $previous = $this->policy($code,$date);
            $this->query('INSERT INTO employee_leave_policy_versions(code,effective_from,rules,changed_by) VALUES (?,?,?,?)',
                [$code,$date,json_encode($values+['label'=>$previous['label']],JSON_THROW_ON_ERROR),$actor['id']]);
            (new UserAccount($this->db))->audit('employee_leave_policy_updated',(int)$actor['id'],null,'leave_policy',null,
                ['code'=>$code,'effective_from'=>$date,'previous'=>array_intersect_key($previous,$values),'current'=>$values]);
        });
    }

    public function policy(string $type,?string $date=null): array
    {
        return $this->calendar->policy($type,$date ?? date('Y-m-d'));
    }

    public static function text(mixed $value,int $limit,string $label,bool $required=true): string
    {
        if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || mb_strlen($value)>$limit
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value)
            || ($required && preg_match('/[^\p{Z}\s]/u',$value)!==1)) {
            throw new DomainException("Enter a valid $label.");
        }
        return trim($value);
    }

    public function query(string $sql,array $values): PDOStatement
    {
        $query = $this->db->prepare($sql);
        $query->execute($values);
        return $query;
    }
}
