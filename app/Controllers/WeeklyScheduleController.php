<?php
declare(strict_types=1);

namespace Dtrms\Controllers;

use DateTimeImmutable;
use DomainException;
use Dtrms\Core\View;
use Dtrms\Middleware\Access;
use Dtrms\Models\WeeklySchedules;
use Dtrms\Services\BrowserSession;
use Dtrms\Services\MonitoringFilters;
use Dtrms\Services\WeeklyCompliance;

final class WeeklyScheduleController
{
    public function __construct(private WeeklySchedules $schedules,private BrowserSession $browser)
    {
    }

    public function show(array $actor): string
    {
        return $this->render($actor);
    }

    public function save(array $actor): string
    {
        try {
            [$now,$week,$id,$path,$role] = $this->context($actor);
            $action = $_POST['action'] ?? '';
            $reason = $_POST['reason'] ?? '';
            if (!$id || !is_string($action) || !is_string($reason)) {
                throw new DomainException('Choose a staff member and a valid schedule action.');
            }
            $this->schedules->change($id,(int) $actor['id'],$week,$_POST['days'] ?? [],$action,trim($reason),$role !== 'staff',$now,$role === 'staff' ? null : $role);
            $_SESSION['weekly_notice'] = 'Weekly work schedule saved.';
            return Access::redirect($path . '?' . http_build_query(['week'=>$week->format('o-\WW')]+($role !== 'staff' ? ['staff'=>$id] : [])));
        } catch (DomainException $error) {
            return $this->render($actor,$error);
        }
    }

    private function context(array $actor): array
    {
        $now = new DateTimeImmutable();
        $role = $actor['role_code'];
        $managed = $role !== 'staff';
        $path = self::managementPath($actor);
        if ($managed && $path === null) {
            throw new DomainException('Schedule management is unavailable.',403);
        }
        if (!$managed && isset($_GET['staff']) && (int)filter_var($_GET['staff'],FILTER_VALIDATE_INT)!==(int)$actor['id']) {
            throw new DomainException('Staff schedule unavailable.',404);
        }
        $first = $this->schedules->start();
        $default = max(WeeklyCompliance::week($now)->format('Y-m-d'),$first);
        if (!$managed && !isset($_GET['week']) && $default<= $now->format('Y-m-d')) {
            $default = (new DateTimeImmutable($default))->modify('+7 days')->format('Y-m-d');
        }
        $week = MonitoringFilters::period(['period'=>'week','week'=>$_GET['week'] ?? (new DateTimeImmutable($default))->format('o-\WW')],$now)['from'];
        $id = $managed ? (int) filter_var($_GET['staff'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : (int) $actor['id'];
        $person = $id ? $this->schedules->managedPerson($id,$role === 'supervisor' ? (int) $actor['id'] : null) : null;
        if (($id && !$person) || ($managed && !$id && isset($_GET['staff']) && $_GET['staff'] !== '')) {
            throw new DomainException('Staff schedule unavailable.',404);
        }
        return [$now,$week,$id,$path ?? '/staff/schedule',$role,$person];
    }

    private function render(array $actor,?DomainException $error = null): string
    {
        try {
            [$now,$week,$id,$path,$role,$person] = $this->context($actor);
        } catch (DomainException $invalid) {
            http_response_code(in_array($invalid->getCode(),[403,404],true) ? $invalid->getCode() : 422);
            return View::render('error',['title'=>'Invalid week','message'=>$invalid->getMessage()]);
        }
        if ($error) {
            http_response_code(in_array($error->getCode(),[403,404,409],true) ? $error->getCode() : 422);
        }
        $row = $id ? $this->schedules->get($id,$week->format('Y-m-d')) : null;
        $message = $_SESSION['weekly_notice'] ?? null;
        unset($_SESSION['weekly_notice']);
        $managed = $role !== 'staff';
        $search = $_GET['q'] ?? '';
        $search = is_string($search) && mb_check_encoding($search,'UTF-8') && mb_strlen($search) <= 100 ? trim($search) : '';
        $history = $row ? $this->schedules->history($id,(int) $row['id']) : [];
        $lastModified = null;
        foreach ($history as $entry) {
            if ($entry['name'] !== null) {
                $lastModified = $entry;
                break;
            }
        }
        return View::render('records/weekly-schedule',[
            'principal'=>$actor,'title'=>$managed ? 'Weekly schedule management' : 'My Weekly Work Schedule',
            'csrf'=>$this->browser->csrf(),'error'=>$error?->getMessage(),'message'=>$message,
            'managed'=>$managed,'hr'=>in_array($role,['hr_manager','hr_officer'],true),'id'=>$id,'path'=>$path,'week'=>$week,'row'=>$row,'start'=>$this->schedules->start(),
            'editable'=>$managed || ($week>$now && !in_array($row['status'] ?? '',['locked','cancelled'],true)),
            'effectiveStatus'=>!empty($row['unlocked_at']) ? 'HR unlocked' :
                ($row && in_array($row['status'],WeeklySchedules::CONFIRMED,true) && $week<=$now ? 'locked' : ($row['status'] ?? null)),
            'staff'=>$managed ? $this->schedules->staffOptions($role === 'supervisor' ? (int) $actor['id'] : null,$search,$id) : [],
            'person'=>$person,'search'=>$search,'history'=>$history,'lastModified'=>$lastModified,
            'dashboard'=>match ($role) {'hr_manager'=>'/hr-manager','hr_officer'=>'/hr-officer','supervisor'=>'/supervisor',default=>'/staff'},
        ]);
    }
    public static function managementPath(array $actor): ?string
    {
        return match (true) {
            Access::permits($actor,'hr_manage_organization','hr_manager') => '/hr-manager/weekly-schedules',
            Access::permits($actor,WeeklySchedules::MANAGE,'hr_officer') => '/hr-officer/weekly-schedules',
            Access::permits($actor,WeeklySchedules::MANAGE,'supervisor')
                && Access::permits($actor,'supervisor_workspace','supervisor') => '/supervisor/weekly-schedules',
            default => null,
        };
    }
}
