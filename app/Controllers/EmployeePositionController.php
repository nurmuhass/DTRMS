<?php
declare(strict_types=1);

namespace Dtrms\Controllers;

use DomainException;
use Dtrms\Core\HttpError;
use Dtrms\Core\View;
use Dtrms\Middleware\Access;
use Dtrms\Models\EmployeePositions;
use Dtrms\Services\BrowserSession;
use Dtrms\Services\DailyReporting;
use Dtrms\Services\EmployeeLeaveCalendar;

final class EmployeePositionController
{
    public const PATH = '/hr-manager/positions';

    public function __construct(private EmployeePositions $positions,private EmployeeLeaveCalendar $calendar,private BrowserSession $browser)
    {
    }

    public function index(array $actor): string
    {
        $date = $_GET['as_of'] ?? date('Y-m-d');
        if (!is_string($date) || !DailyReporting::validDate($date)) {
            return HttpError::response(422,'invalid_position_date','Choose a valid effective date.');
        }
        $position = self::id('position');
        $page = max(1,self::id('page',10000));
        $search = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']),0,120) : '';
        $department = self::id('department');
        $status = is_string($_GET['classification'] ?? null) ? $_GET['classification'] : '';
        $staff = $this->positions->staff($date,$position,$page,Access::permits($actor,'hr_manage_officers'),$search,$department,$status);
        return $this->view($actor,'positions','Position and Leave Policy Management',[
            'search'=>$search,'department'=>$department,'status'=>$status,'departments'=>$this->positions->departments(),
            'date'=>$date,'position'=>$position,'positions'=>$this->positions->positions($date),'staff'=>array_slice($staff,0,25),
            'next'=>count($staff)>25,'page'=>$page,
        ]);
    }

    public function form(array $actor,?string $error=null): string
    {
        $id = self::id('id');
        $versions = $id ? $this->positions->versions($id) : [];
        if (isset($_GET['id']) && !$versions) {
            return HttpError::response(404,'position_unavailable','Position unavailable.');
        }
        $latest = $versions[0] ?? null;
        $today = date('Y-m-d');
        return $this->view($actor,'position-form',$id?'Edit position':'Create position',[
            'id'=>$id,'latest'=>$latest,'versions'=>$versions,'error'=>$error,'today'=>$today,
            'start'=>$latest && $latest['effective_from'] >= $today
                ? (new \DateTimeImmutable($latest['effective_from']))->modify('+1 day')->format('Y-m-d') : $today,
        ]);
    }

    public function save(array $actor): string
    {
        $id = self::id('id');
        if (isset($_GET['id']) && !$id) {
            return HttpError::response(404,'position_unavailable','Position unavailable.');
        }
        try {
            $this->positions->save($actor,$id,$_POST);
            return Access::redirect(self::PATH);
        } catch (DomainException $error) {
            http_response_code($error->getCode() ?: 422);
            return $this->form($actor,$error->getMessage());
        }
    }

    public function assignment(array $actor,?string $error=null): string
    {
        $id = self::id('id');
        $employee = $this->positions->employee($id,$actor);
        if (!$employee) {
            return HttpError::response(404,'employee_unavailable','Employee unavailable.');
        }
        $today = date('Y-m-d');
        $history = $this->positions->history($id);
        $date = $_GET['effective_from'] ?? $today;
        if (!is_string($date) || !DailyReporting::validDate($date) || $date < $today) {
            $date = $today;
        }
        $current = $this->positions->forEmployee($id,$today);
        $annual = $this->calendar->balanceAt($id,$employee['leave_grade'],'annual',(int)date('Y'),$today)['entitlement'];
        $casual = $this->calendar->balanceAt($id,$employee['leave_grade'],'casual',(int)date('Y'),$today)['entitlement'];
        return $this->view($actor,'position-assignment','Employee position and entitlements',[
            'verification'=>$this->positions->verification($id,$today),'verifications'=>$this->positions->verifications($id),
            'reconciliations'=>$this->positions->openingReconciliations($id),
            'employee'=>$employee,'current'=>$current,'annual'=>$annual,'casual'=>$casual,'history'=>$history,
            'date'=>$date,'today'=>$today,'error'=>$error,
            'positions'=>array_filter($this->positions->positions($date),static fn (array $position): bool => (bool)$position['is_active']),
        ]);
    }

    public function assign(array $actor): string
    {
        $id = self::id('id');
        try {
            $position = (int)filter_var($_POST['position'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $this->positions->assign($actor,$id,$position,$_POST);
            return Access::redirect(self::PATH . '/assign?id=' . $id);
        } catch (DomainException $error) {
            http_response_code($error->getCode() ?: 422);
            return $this->assignment($actor,$error->getMessage());
        }
    }

    public function verify(array $actor): string
    {
        $id = self::id('id');
        try {
            $this->positions->verify($actor,$id,$_POST);
            return Access::redirect(self::PATH . '/assign?id=' . $id);
        } catch (DomainException $error) {
            http_response_code($error->getCode() ?: 422);
            return $this->assignment($actor,$error->getMessage());
        }
    }

    public function reconcileOpening(array $actor): string
    {
        $id = self::id('id');
        try {
            $this->positions->reconcileOpening($actor,$id,$_POST);
            return Access::redirect(self::PATH . '/assign?id=' . $id);
        } catch (DomainException $error) {
            http_response_code($error->getCode() ?: 422);
            return $this->assignment($actor,$error->getMessage());
        }
    }

    private function view(array $actor,string $view,string $title,array $data): string
    {
        return View::render('hr/' . $view,$data + [
            'principal'=>$actor,'title'=>$title,'csrf'=>$this->browser->csrf(),'message'=>null,'error'=>null,
        ]);
    }

    private static function id(string $key,int $max=PHP_INT_MAX): int
    {
        return (int)filter_var($_GET[$key] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>$max]]);
    }
}
