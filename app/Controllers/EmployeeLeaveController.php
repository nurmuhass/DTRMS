<?php
declare(strict_types=1);

namespace Dtrms\Controllers;

use DomainException;
use DateTimeImmutable;
use Dtrms\Models\SubmissionMonitoring;
use Dtrms\Core\HttpError;
use Dtrms\Core\View;
use Dtrms\Middleware\Access;
use Dtrms\Services\BrowserSession;
use Dtrms\Services\DailyReporting;
use Dtrms\Services\EmployeeLeave;
use Dtrms\Services\EmployeeLeaveCalendar;
use Dtrms\Services\LeaveAttachments;
use Dtrms\Services\ReportExports;

final class EmployeeLeaveController
{
    public function __construct(private EmployeeLeave $leave,private LeaveAttachments $files,private BrowserSession $browser,private SubmissionMonitoring $monitor)
    {
    }

    public function index(array $actor): string
    {
        if (EmployeeLeave::office($actor)) {
            return Access::redirect('/leave/review');
        }
        $id = (int)$actor['id'];
        $person = $this->leave->profile($id);
        $year = self::number($_GET['year'] ?? date('Y'),9999);
        if ($year<1900) {
            $year = (int)date('Y');
        }
        $page = self::page();
        $legacy = $this->leave->query("SELECT l.leave_type,l.start_date,l.end_date,l.status,l.decision_note FROM staff_leaves l
            LEFT JOIN employee_leave_requests request ON request.approved_leave_id=l.id
            WHERE l.user_id=? AND request.id IS NULL ORDER BY l.id DESC LIMIT 25",[$id])->fetchAll();
        return $this->render($actor,'index','Leave Management',[
            'person'=>$person,'balances'=>$this->leave->balances($person,$year),'year'=>$year,'page'=>$page,
            'positionTerms'=>$this->leave->classification($id,$year),
            'yearRecord'=>$this->leave->query('SELECT * FROM employee_leave_years WHERE user_id=? AND leave_year=?',[$id,$year])->fetch() ?: null,
            'transactions'=>$this->leave->query("SELECT t.*,h.request_id,h.action,h.acted_at
                FROM employee_leave_year_transactions t JOIN employee_leave_history h ON h.id=t.history_id
                WHERE t.user_id=? AND t.leave_year=? ORDER BY h.id DESC LIMIT 50",[$id,$year])->fetchAll(),
            'requests'=>$this->leave->own($id,$page),'legacy'=>$legacy,'policies'=>$this->leave->policies(),
            'counts'=>$this->leave->query('SELECT stage,COUNT(*) AS total FROM employee_leave_requests WHERE user_id=? GROUP BY stage',[$id])->fetchAll(),
        ]);
    }

    public function form(array $actor, array $input = [], ?string $error = null): string
    {
        if (EmployeeLeave::office($actor)) {
            return $this->error(403,'Office accounts cannot apply for personal leave.');
        }
        $id = self::number($_GET['id'] ?? 0);
        if (isset($_GET['id']) && !$id) {
            return $this->error(404,'Returned leave request unavailable.');
        }
        $request = $id ? $this->leave->find($id) : null;
        if ($id && (!$request || (int)$request['user_id']!==(int)$actor['id'] || $request['stage']!=='returned')) {
            return $this->error(404,'Returned leave request unavailable.');
        }
        $person = $this->leave->profile((int)$actor['id']);
        return $this->render($actor,'form',$id?'Correct leave application':'Apply for leave',[
            'id'=>$id,'request'=>$request,'person'=>$person,'policies'=>$this->leave->policies(),
            'fields'=>$input + ($request ? ['type'=>$request['type_code']]+$request : []),'error'=>$error,
        ]);
    }

    public function save(array $actor): string
    {
        if (EmployeeLeave::office($actor)) {
            return $this->error(403,'Office accounts cannot apply for personal leave.');
        }
        $id = self::number($_GET['id'] ?? 0);
        if (isset($_GET['id']) && !$id) {
            return $this->error(404,'Returned leave request unavailable.');
        }
        try {
            $id = $this->leave->submit($actor,$_POST,$_FILES['document'] ?? null,$id);
            return Access::redirect('/leave/view?id=' . $id);
        } catch (DomainException $error) {
            http_response_code($error->getCode() ?: 422);
            return $this->form($actor,$_POST,$error->getMessage());
        }
    }

    public function preview(array $actor): string
    {
        if (EmployeeLeave::office($actor)) {
            return $this->error(403,'Office accounts cannot apply for personal leave.');
        }
        header('Content-Type: application/json; charset=UTF-8');
        try {
            $type = EmployeeLeave::text($_GET['type'] ?? null,32,'leave type');
            $start = EmployeeLeave::text($_GET['start'] ?? null,10,'start date');
            $end = EmployeeLeave::text($_GET['end'] ?? null,10,'end date');
            $days = $this->leave->preview((int)$actor['id'],$start,$end,$type);
            return json_encode($days,JSON_THROW_ON_ERROR);
        } catch (DomainException $invalid) {
            http_response_code(422);
            return json_encode(['error'=>$invalid->getMessage()],JSON_THROW_ON_ERROR);
        }
    }

    public function detail(array $actor, ?string $error = null): string
    {
        $request = $this->visible($actor);
        if (!$request) {
            return $this->error(404,'Leave request unavailable.');
        }
        $canSeeBalance = Access::permits($actor,EmployeeLeave::HR) || Access::permits($actor,EmployeeLeave::CONTROL);
        $balanceYears = [];
        if ($canSeeBalance) {
            $first = (int)substr($request['start_date'],0,4);
            $last = (int)substr($request['end_date'],0,4);
            $year = self::number($_GET['year'] ?? $first,9999);
            $balanceYears = $this->leave->annualSummary((int)$request['user_id'],max($first,min($last,$year)),$request['start_date']);
        }
        $duty = $actor['role_code']==='supervisor' || $canSeeBalance || (int)$actor['id']===(int)$request['hod_id']
            ? $this->dutyDays($request) : [];
        $snapshot = json_decode($request['position_snapshot'] ?? 'null',true,16,JSON_THROW_ON_ERROR);
        $allowancePolicy = $request['type_code']==='annual'
            ? $this->leave->classification((int)$request['user_id'],(int)substr($request['start_date'],0,4),$request['start_date']) : null;
        if ($allowancePolicy && isset($snapshot['verification_id'])) {
            $allowancePolicy = $snapshot;
        }
        return $this->render($actor,'detail','Leave application #' . $request['id'],[
            'allowancePolicy'=>$allowancePolicy,
            'paymentInput'=>$error===null ? [] : array_filter($_POST,'is_string'),
            'request'=>$request,'mayDownload'=>$this->leave->mayDownload($actor,$request),'balanceSummary'=>$balanceYears,'duty'=>$duty,'history'=>$this->leave->history((int)$request['id']),'mayAct'=>$this->leave->mayAct($actor,$request),
            'allowanceCorrections'=>(int)$request['finance_request']===(int)$request['id'] &&
                ((int)$actor['id']===(int)$request['user_id'] || Access::permits($actor,EmployeeLeave::HR) || Access::permits($actor,EmployeeLeave::PAYMENT))
                ? $this->leave->query('SELECT c.*,u.name AS recorder FROM employee_annual_allowance_corrections c
                    JOIN users u ON u.id=c.recorded_by WHERE c.user_id=? AND c.leave_year=? ORDER BY c.effective_from DESC,c.id DESC',
                    [$request['user_id'],$request['allowance_year'] ?? substr($request['start_date'],0,4)])->fetchAll() : [],
            'reportConflicts'=>Access::permits($actor,EmployeeLeave::HR) && $request['approved_leave_id'] ?
                $this->leave->query('SELECT r.reference_number,r.report_date,c.flagged_at FROM employee_leave_report_conflicts c
                    JOIN daily_reports r ON r.id=c.report_id WHERE c.leave_id=? ORDER BY r.report_date',[$request['approved_leave_id']])->fetchAll() : [],
            'own'=>!EmployeeLeave::office($actor) && (int)$actor['id']===(int)$request['user_id'],'error'=>$error,
            'stages'=>json_decode($request['stages'],true,16,JSON_THROW_ON_ERROR),
        ]);
    }

    private function dutyDays(array $request): array
    {
        $from = new DateTimeImmutable($request['start_date']);
        $to = new DateTimeImmutable($request['end_date']);
        $now = new DateTimeImmutable();
        $facts = array_column($this->monitor->dutySchedule(null,0,(int)$request['user_id'],$from,$to,$now,true),null,'work_date');
        $days = [];
        for ($date=$from;$date<=$to;$date=$date->modify('+1 day')) {
            $key = $date->format('Y-m-d');
            $row = $facts[$key] ?? null;
            $schedule = !$row ? 'Schedule unavailable' : ($row['schedule_status']==='missing'?'Schedule Not Submitted':
                ($row['scheduled']?'Scheduled':'Not Scheduled'));
            $expected = $schedule==='Scheduled' && !$row['on_leave'] && !$row['approved_absence'];
            $duty = match (true) {
                $key>$now->format('Y-m-d')=>'Attendance unavailable',
                !empty($row['actual']) && !empty($row['recorded_times'])=>'On Duty (reported)',
                !empty($row['approved_absence'])=>'Not on Duty (approved absence)',
                default=>'Attendance unavailable',
            };
            $leave = !empty($row['on_leave']) || $request['stage']==='processed' ? 'On Approved Leave'
                : (in_array($request['stage'],['supervisor','hod','hr','control','final','returned'],true)?'Pending Leave':'');
            $days[] = [$key,$schedule,$expected?'Expected on duty':($row && $schedule!=='Schedule Not Submitted'?'Not expected on duty':'Expectation unavailable'),$duty,$leave];
        }
        return $days;
    }

    public function decide(array $actor): string
    {
        if (!$this->visible($actor)) {
            return $this->error(404,'Leave request unavailable.');
        }
        $id = self::number($_GET['id'] ?? 0);
        try {
            $this->leave->decide($id,$actor,$_POST);
            return Access::redirect('/leave/view?id=' . $id);
        } catch (DomainException $error) {
            http_response_code($error->getCode() ?: 422);
            return $this->detail($actor,$error->getMessage());
        }
    }

    public function download(array $actor): string
    {
        $request = $this->visible($actor);
        $document = !empty($request['attachment_path']) && $this->leave->mayDownload($actor,$request) ? $this->files->download($request['attachment_path']) : null;
        if (!$document) {
            return $this->error(404,'Document unavailable.');
        }
        header('Content-Type: ' . $document['mime']);
        header('Content-Disposition: attachment; filename="' . $document['name'] . '"');
        return $document['bytes'];
    }

    public function review(array $actor): string
    {
        try {
            [$where,$args,$filters] = $this->reviewScope($actor);
        } catch (DomainException $error) {
            return $this->error($error->getCode() ?: 422,$error->getMessage());
        }
        $registerYear = $filters['year'] ? ' AND finance.leave_year=' . (int)$filters['year'] : '';
        $from = " FROM employee_leave_requests l JOIN employee_leave_policies p ON p.code=l.type_code JOIN departments d ON d.id=l.department_id JOIN users employee ON employee.id=l.user_id
            LEFT JOIN employee_annual_allowances finance ON l.type_code='annual' AND l.allowance AND l.stage='processed'
                AND finance.user_id=l.user_id AND finance.leave_year=COALESCE(l.allowance_year,YEAR(l.start_date))"
            . $registerYear . ' WHERE ' . $where;
        $page = self::page();
        $fields = "l.id,l.employee_name,employee.staff_id,l.employee_position,d.name AS department,COALESCE(l.type_label,p.label) AS label,
            l.start_date,l.end_date,l.working_days,l.stage,
            CASE WHEN finance.request_id=l.id THEN finance.status WHEN finance.request_id IS NOT NULL THEN 'covered' END AS payment_status,
            IF(finance.request_id=l.id,finance.amount,NULL) AS allowance_amount";
        $hr = Access::permits($actor,EmployeeLeave::HR);
        $format = $_GET['format'] ?? '';
        if ($format !== '') {
            if (!$hr || !in_array($format,['pdf','xlsx'],true)) {
                return $this->error(403,'This export is unavailable.');
            }
            $rows = $this->leave->query("SELECT $fields" . $from . ' ORDER BY l.id DESC LIMIT 1001',$args)->fetchAll();
            if (count($rows)>1000) {
                return $this->error(422,'Narrow filters to 1,000 requests or fewer.');
            }
            return $this->export($rows,$format,$actor);
        }
        $counts = $this->leave->query('SELECT l.stage,COUNT(*) AS total' . $from . ' GROUP BY l.stage',$args)->fetchAll();
        $rows = $this->leave->query("SELECT $fields" . $from . ' ORDER BY l.id DESC LIMIT 25 OFFSET ' . (($page-1)*25),$args)->fetchAll();
        $control = Access::permits($actor,EmployeeLeave::CONTROL);
        $activity = $control && (($_GET['control_activity'] ?? '')==='all' || $filters['status']==='rejected' || ($filters['type']!=='' && $filters['type']!=='annual'));
        $pendingControl = $control ? (int)$this->leave->query("SELECT COUNT(*) FROM employee_leave_requests
            WHERE type_code='annual' AND stage='control'",[])->fetchColumn() : 0;
        $controlSections = $control && !$activity ? $this->controlSections($fields,$from,$args,$page) : [];
        $canSeeBalances = $hr || $control;
        $departmentOptions = $this->leave->query('SELECT id,name FROM departments ORDER BY name',[])->fetchAll();
        $staff = $canSeeBalances && $filters['employee'] ? $this->leave->profile($filters['employee']) : [];
        $year = $filters['year'] ?: (int)date('Y');
        return $this->render($actor,'review',Access::permits($actor,EmployeeLeave::CONTROL) ? 'Internal Control leave dashboard' : 'Leave review and processing',[
            'requests'=>$rows,'control'=>$control,'activity'=>$activity,'pendingControl'=>$pendingControl,'controlSections'=>$controlSections,'counts'=>$counts,'filters'=>$filters,'departments'=>$departmentOptions,'page'=>$page,'hr'=>$hr,'canSeeBalances'=>$canSeeBalances,
            'policies'=>$this->leave->policies(),'employee'=>$staff,
            'employees'=>$canSeeBalances ? $this->leave->query('SELECT id,name,staff_id FROM users ORDER BY name,id',[])->fetchAll() : [],'year'=>$year,'balances'=>$staff ? $this->leave->balances($staff,$year) : [],
            'onLeave'=>$hr ? (int)$this->leave->query("SELECT COUNT(DISTINCT user_id) FROM staff_leaves
                WHERE status='approved' AND ? BETWEEN start_date AND end_date",[date('Y-m-d')])->fetchColumn() : null,
            'outstanding'=>$hr ? count((new \Dtrms\Services\AnnualAllowanceRegister($this->leave))->rows($year,0,0,'','unpaid')) : null,
        ]);
    }

    public function allowances(array $actor): string
    {
        $canPay = Access::permits($actor,EmployeeLeave::PAYMENT) && !Access::permits($actor,EmployeeLeave::CONTROL);
        $control = Access::permits($actor,EmployeeLeave::CONTROL);
        if (!$control && !$canPay && !Access::permits($actor,EmployeeLeave::HR)) {
            return $this->error(403,'The annual allowance register is unavailable.');
        }
        $title = 'Annual Leave Allowance Payment Register';
        $year = self::number($_GET['year'] ?? date('Y'),9999);
        $department = self::number($_GET['department'] ?? 0);
        $employee = self::number($_GET['employee'] ?? 0);
        $location = $_GET['location'] ?? '';
        $status = $_GET['status'] ?? ($control ? 'combined' : 'unpaid');
        $format = $_GET['format'] ?? '';
        if ($year<1900 || !in_array($status,['','combined','paid','unpaid','ineligible'],true)
            || !in_array($format,['','pdf','xlsx','csv'],true) || !is_string($location) || mb_strlen($location)>250) {
            return $this->error(422,'Choose valid register filters.');
        }
        $register = new \Dtrms\Services\AnnualAllowanceRegister($this->leave);
        $rows = $register->rows($year,$department,$employee,$location,$status);
        $totals = $register::totals($rows);
        $departments = $this->leave->query('SELECT id,name FROM departments ORDER BY name',[])->fetchAll();
        $employees = $this->leave->query('SELECT id,name,staff_id FROM users ORDER BY name,id',[])->fetchAll();
        $filters = compact('year','department','employee','location','status');
        if ($format==='') {
            return $this->render($actor,'allowances',$title,compact('rows','totals','filters','departments','employees','canPay','control'));
        }
        if (count($rows)>1000) {
            return $this->error(422,'Narrow the register to 1,000 employees or fewer.');
        }
        $departmentName = array_column($departments,'name','id')[$department] ?? 'All departments';
        $employeeName = array_column($employees,'name','id')[$employee] ?? 'All employees';
        $period = "$year | $departmentName | " . ($location ?: 'All locations') . " | $employeeName | "
            . ($status ?: 'All statuses') . ' | Generated ' . date('Y-m-d H:i T');
        $headers = ['Staff ID','Employee','Department','Position','Location','Leave year','Applications','Approved days',
            'Allowance (NGN)','Status','Completed','Payment date','Reference','Remarks','Processed by','Review reason'];
        $columns = ['staff_id','name','department','position','location','year','count','days','amount','status',
            'completed','payment_date','reference','remarks','recorder','reason'];
        $records = array_map(static fn(array $row): array => array_map(static fn(string $key) => $row[$key],$columns),$rows);
        $summary = [];
        foreach ($totals as $label=>$value) {
            $summary[] = [$label,$value];
        }
        $bytes = match ($format) {
            'xlsx'=>ReportExports::xlsx([['Annual Leave Allowances',$headers,$records,[]],
                ['Totals',['Measure','Value'],$summary,[]]],$period),
            'pdf'=>ReportExports::pdfDocument(static function () use ($title,$period,$headers,$records,$summary): void {
                require BASE_PATH . '/resources/views/employee-leave/allowance-pdf.php';
            }),
            'csv'=>self::allowanceCsv([[$title],[$period],$headers,...$records,[],...$summary]),
        };
        header('Content-Type: ' . match ($format) {
            'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pdf'=>'application/pdf',
            'csv'=>'text/csv; charset=UTF-8',
        });
        header('Content-Disposition: attachment; filename="annual-leave-allowances-' . $year . '.' . $format . '"');
        header('Cache-Control: no-store');
        return $bytes;
    }

    private static function allowanceCsv(array $rows): string
    {
        $stream = fopen('php://temp','w+b');
        foreach ($rows as $row) {
            $row = array_map(static fn($cell) => is_string($cell) && preg_match('/^(?:\s*[=+@-]|[\t\r\n])/u',$cell)
                ? "'" . $cell : $cell,$row);
            fputcsv($stream,$row,',','"','');
        }
        rewind($stream);
        $bytes = stream_get_contents($stream);
        fclose($stream);
        return $bytes;
    }

    private function controlSections(string $fields,string $from,array $args,int $page): array
    {
        $lastReview = "(SELECT h.action FROM employee_leave_history h WHERE h.request_id=l.id AND h.stage='control'
            AND h.action IN ('approve','return','reject') ORDER BY h.id DESC LIMIT 1)";
        $entered = "(SELECT h.acted_at FROM employee_leave_history h WHERE h.request_id=l.id AND h.stage='hr'
            AND h.action='approve' ORDER BY h.id DESC LIMIT 1)";
        $conditions = [
            'Pending Internal Control Review'=>"l.stage='control'",
            'Completed Internal Control Reviews'=>"l.stage<>'control' AND $lastReview='approve'",
            'Returned to HR for clarification'=>"l.stage<>'control' AND $lastReview='return'",
        ];
        $sections = [];
        foreach ($conditions as $label=>$condition) {
            $source = $from . " AND l.type_code='annual' AND ($condition)";
            $matches = $this->leave->query("SELECT $fields,$entered AS entered_control" . $source
                . ' ORDER BY entered_control DESC,l.id DESC LIMIT 26 OFFSET ' . (($page-1)*25),$args)->fetchAll();
            $sections[$label] = ['rows'=>array_slice($matches,0,25),'next'=>count($matches)>25,
                'count'=>(int)$this->leave->query('SELECT COUNT(*)' . $source,$args)->fetchColumn()];
        }
        return $sections;
    }

    private function reviewScope(array $actor): array
    {
        $id = (int)$actor['id'];
        $hr = Access::permits($actor,EmployeeLeave::HR);
        $control = Access::permits($actor,EmployeeLeave::CONTROL);
        $payment = Access::permits($actor,EmployeeLeave::PAYMENT);
        $all = $hr || $control;
        $scope = $all ? '1=1' : "(l.user_id<>? AND (l.supervisor_id=? OR l.hod_id=? OR
            EXISTS (SELECT 1 FROM effective_staff_supervisors es WHERE es.staff_id=l.user_id
                AND es.supervisor_id=? AND employee.department_id=l.department_id)"
                . ($payment ? " OR (l.stage='processed' AND l.allowance)" : '') . '))';
        $args = $all ? [] : [$id,$id,$id,$id];
        $filters = [
            'q'=>EmployeeLeave::text($_GET['q'] ?? '',150,'employee search',false),
            'department'=>self::number($_GET['department'] ?? 0),'employee'=>self::number($_GET['employee'] ?? 0),
            'year'=>self::number($_GET['year'] ?? 0,9999),
            'position'=>EmployeeLeave::text($_GET['position'] ?? '',120,'position',false),
            'type'=>EmployeeLeave::text($_GET['type'] ?? '',32,'leave type',false),
            'from'=>EmployeeLeave::text($_GET['from'] ?? '',10,'start date',false),
            'until'=>EmployeeLeave::text($_GET['until'] ?? '',10,'end date',false),
            'stage'=>EmployeeLeave::text($_GET['stage'] ?? '',24,'stage',false),
            'status'=>EmployeeLeave::text($_GET['status'] ?? '',20,'status',false),
            'payment'=>EmployeeLeave::text($_GET['payment'] ?? '',20,'payment status',false),
        ];
        foreach (['department'=>'department_id','employee'=>'user_id','type'=>'type_code','stage'=>'stage'] as $key=>$column) {
            if ($filters[$key]!=='' && $filters[$key]!==0) {
                $scope .= " AND l.$column=?";
                $args[] = $filters[$key];
            }
        }
        if ($filters['q']!=='') {
            $scope .= ' AND (INSTR(l.employee_name,?)>0 OR INSTR(employee.staff_id,?)>0)';
            array_push($args,$filters['q'],$filters['q']);
        }
        if ($filters['payment']!=='') {
            if ((!$hr && !$payment) || !in_array($filters['payment'],['paid','outstanding'],true)) {
                throw new DomainException('This payment filter is unavailable.',($hr || $payment)?422:403);
            }
            $scope .= ' AND finance.request_id=l.id AND finance.status=?';
            $args[] = $filters['payment'];
        }
        if ($filters['year'] && $filters['year']<1900) {
            throw new DomainException('Choose a valid calendar leave year.');
        }
        if ($filters['year']) {
            $scope .= ' AND l.start_date<=? AND l.end_date>=?';
            $args[] = $filters['year'] . '-12-31';
            $args[] = $filters['year'] . '-01-01';
        }
        if ($filters['position']!=='') {
            $scope .= " AND l.employee_position LIKE ? ESCAPE '!'";
            $args[] = '%' . strtr($filters['position'],['!'=>'!!','%'=>'!%','_'=>'!_']) . '%';
        }
        foreach (['from'=>'end_date>=?','until'=>'start_date<=?'] as $key=>$comparison) {
            if ($filters[$key]!=='') {
                if (!DailyReporting::validDate($filters[$key])) {
                    throw new DomainException('Choose valid dates.');
                }
                $scope .= ' AND l.' . $comparison;
                $args[] = $filters[$key];
            }
        }
        if ($filters['from']!=='' && $filters['until']!=='' && $filters['from']>$filters['until']) {
            throw new DomainException('Choose dates in chronological order.');
        }
        $scope .= match ($filters['status']) {
            'pending'=>" AND l.stage IN ('supervisor','hod','hr','control','final')",
            'approved'=>" AND l.stage='processed'",
            'rejected'=>" AND l.stage='rejected'",
            'returned'=>" AND l.stage='returned'",
            'cancelled'=>" AND l.stage='cancelled'",
            ''=>'',
            default=>throw new DomainException('Choose a valid approval status.'),
        };
        return [$scope,$args,$filters];
    }

    private function export(array $rows,string $format,array $actor): string
    {
        $heads = ['Reference','Employee','Position','Department','Leave type','Start','End','Working days','Stage','Allowance payment status','Allowance (NGN)'];
        $data = array_map(static fn (array $row): array => [
            (int)$row['id'],$row['employee_name'],$row['employee_position'],$row['department'],$row['label'],$row['start_date'],$row['end_date'],
            (int)$row['working_days'],EmployeeLeave::STAGES[$row['stage']],$row['payment_status'],$row['allowance_amount'],
        ],$rows);
        $this->leave->auditExport((int)$actor['id'],$format,count($data));
        header('Content-Disposition: attachment; filename="employee-leave.' . $format . '"');
        header('Content-Type: ' . ($format==='pdf'?'application/pdf':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
        if ($format==='xlsx') {
            return ReportExports::xlsx([['Employee leave',$heads,$data,[13,28,24,24,24,14,14,15,30,25,21]]],'Employee leave register');
        }
        return ReportExports::pdfDocument(static function () use ($heads,$data): void {
            echo '<h1>Employee leave register</h1><table style="font-size:9px;width:100%"><thead><tr>';
            foreach ($heads as $head) {
                echo '<th>' . e($head) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($data as $row) {
                echo '<tr>';
                foreach ($row as $cell) {
                    echo '<td>' . e((string)$cell) . '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table>';
        });
    }

    public function balanceRegister(array $actor): string
    {
        if (!Access::permits($actor,EmployeeLeave::HR) && !Access::permits($actor,EmployeeLeave::CONTROL)) {
            return $this->error(403,'Leave balances are unavailable to your account.');
        }
        $year = self::number($_GET['year'] ?? date('Y'),9999);
        if ($year<1900) {
            return $this->error(422,'Select a valid entitlement year.');
        }
        $department = self::number($_GET['department'] ?? 0);
        $page = self::page();
        $people = $this->leave->query('SELECT u.id,u.name,u.staff_id,u.leave_grade,d.name AS department FROM users u
            JOIN departments d ON d.id=u.department_id JOIN roles r ON r.id=u.role_id
            WHERE u.is_active AND r.code NOT IN (\'hr_manager\',\'hr_officer\',\'internal_control\') AND (?=0 OR d.id=?)
            ORDER BY u.name,u.id LIMIT 26 OFFSET ' . (($page-1)*25),[$department,$department])->fetchAll();
        $hasNext = count($people)>25;
        $rows = [];
        foreach (array_slice($people,0,25) as $person) {
            $rows[] = $person + ['balances'=>$this->leave->balances($person,$year)];
        }
        return $this->render($actor,'balance-register','Employee leave balances',[
            'rows'=>$rows,'year'=>$year,'department'=>$department,'page'=>$page,'hasNext'=>$hasNext,
            'departments'=>$this->leave->query('SELECT id,name FROM departments ORDER BY name',[])->fetchAll(),
        ]);
    }

    public function policy(array $actor, ?string $error = null): string
    {
        $asOf = $_GET['as_of'] ?? date('Y-m-d');
        if (!is_string($asOf) || !DailyReporting::validDate($asOf)) {
            return $this->error(422,'Choose a valid policy date.');
        }
        return $this->render($actor,'policy','Leave policies',[
            'policies'=>$this->leave->policies($asOf),'error'=>$error,'asOf'=>$asOf,
            'versions'=>$this->leave->query("SELECT v.code,v.effective_from,p.label,u.name AS changer FROM employee_leave_policy_versions v
                JOIN employee_leave_policies p ON p.code=v.code LEFT JOIN users u ON u.id=v.changed_by
                WHERE v.changed_by IS NOT NULL ORDER BY v.effective_from DESC,p.label LIMIT 100",[])->fetchAll(),
        ]);
    }

    public function savePolicy(array $actor): string
    {
        try {
            $this->leave->updatePolicy($actor,$_POST);
            return Access::redirect('/leave/policies' . (isset($_POST['effective_from']) ? '?as_of=' . rawurlencode($_POST['effective_from']) : ''));
        } catch (DomainException $error) {
            http_response_code($error->getCode() ?: 422);
            return $this->policy($actor,$error->getMessage());
        }
    }

    private function visible(array $actor): ?array
    {
        $request = $this->leave->find(self::number($_GET['id'] ?? 0));
        return $request && $this->leave->mayView($actor,$request) ? $request : null;
    }

    private function render(array $actor,string $view,string $title,array $data): string
    {
        return View::render('employee-leave/' . $view,$data + ['principal'=>$actor,'title'=>$title,'csrf'=>$this->browser->csrf(),'error'=>null]);
    }

    private function error(int $status,string $message): string
    {
        return HttpError::response($status,'leave_unavailable',$message);
    }

    private static function number(mixed $value,int $maximum=PHP_INT_MAX): int
    {
        return (int)filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>$maximum]]);
    }

    private static function page(): int
    {
        return max(1,self::number($_GET['page'] ?? 1,10000));
    }
}
