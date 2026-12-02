<?php
declare(strict_types=1);

namespace Dtrms\Controllers;

use DateTimeImmutable;
use DomainException;
use Dtrms\Core\View;
use Dtrms\Middleware\Access;
use Dtrms\Models\HrReviews;
use Dtrms\Models\SubmissionMonitoring;
use Dtrms\Services\BrowserSession;
use Dtrms\Services\StaffAbsences;
use Dtrms\Services\WeeklyCompliance;

final class StaffAbsenceController
{
    public function __construct(private StaffAbsences $absences, private SubmissionMonitoring $monitor, private BrowserSession $browser)
    {
    }

    public static function canRead(array $actor): bool
    {
        return self::supervisor($actor) || Access::permits($actor,'staff_workspace','staff')
            || Access::permits($actor,HrReviews::READ,HrReviews::ROLES);
    }

    private static function supervisor(array $actor): bool
    {
        return Access::permits($actor,'supervisor_workspace','supervisor');
    }

    private static function canDecide(array $actor): bool
    {
        return Access::permits($actor,HrReviews::READ,HrReviews::ROLES) && Access::permits($actor,HrReviews::DECIDE,HrReviews::ROLES);
    }

    public function show(array $actor, ?string $error = null): string
    {
        if (!self::canRead($actor)) {
            return self::error(403,'You cannot access absence requests.');
        }
        $id = self::id($_GET['id'] ?? null);
        $record = $id ? $this->record($actor,$id) : null;
        if (isset($_GET['id']) && !$record) {
            return self::error(404,'This absence request is unavailable.');
        }
        $supervisor = self::supervisor($actor);
        $roster = $supervisor ? $this->absences->assigned((int) $actor['id']) : [];
        $currentlyAssigned = $record && $supervisor
            && in_array((int) $record['staff_id'],array_map('intval',array_column($roster,'id')),true);
        $canEdit = $currentlyAssigned && $record['status'] === 'pending';
        $week = $summary = null;
        $scheduleDates = '';
        if ($record && (!$supervisor || $currentlyAssigned)) {
            $now = new DateTimeImmutable();
            $week = WeeklyCompliance::week(new DateTimeImmutable($record['scheduled_date'],$now->getTimezone()));
            $staff = (int) $record['staff_id'];
            $until = $week->modify('+6 days');
            $summary = $this->monitor->dashboard(['staff'=>$staff],$week,$until,$now)['rows'][0] ?? null;
            $scheduleDates = $summary['selected_dates'] ?? implode(', ', $this->monitor->scheduledDates($staff,$week,$until,$now));
        }
        return View::render('absences/index', [
            'principal'=>$actor,'title'=>'Scheduled-day absences','csrf'=>$this->browser->csrf(),'error'=>$error,
            'record'=>$record,'roster'=>$roster,'canEdit'=>$canEdit,'canDecide'=>self::canDecide($actor),'supervisor'=>$supervisor,
            'week'=>$week,'summary'=>$summary,'scheduleDates'=>$scheduleDates,'history'=>$record ? $this->absences->history($id) : [],
            'listing'=>$record ? null : $this->absences->listing($actor,self::id($_GET['page'] ?? null)),
        ]);
    }

    public function save(array $actor): string
    {
        if (!self::canRead($actor) || (!self::supervisor($actor) && !self::canDecide($actor))) {
            return self::error(403,'You cannot change absence requests.');
        }
        $id = self::id($_GET['id'] ?? null);
        $record = $id ? $this->record($actor,$id) : null;
        if (isset($_GET['id']) && !$record) {
            return self::error(404,'This absence request is unavailable.');
        }
        $action = $_POST['action'] ?? '';
        try {
            $now = new DateTimeImmutable();
            if ($action === 'save' && self::supervisor($actor)) {
                $staff = $record ? (int) $record['staff_id'] : self::id($_POST['staff'] ?? null);
                $id = $this->absences->save((int) $actor['id'],$staff,$id,$_POST,$this->monitor,$now);
            } elseif ($record && is_string($action)) {
                $this->absences->decide($actor,$record,$action,$_POST['comment'] ?? '',self::canDecide($actor),$this->monitor,$now);
            } else {
                return self::error(403,'This action is unavailable.');
            }
            return Access::redirect('/absences?id=' . $id);
        } catch (DomainException $error) {
            http_response_code(in_array($error->getCode(),[403,404,409],true) ? $error->getCode() : 422);
            return $this->show($actor,$error->getMessage());
        }
    }

    private function record(array $actor, int $id): ?array
    {
        $record = $this->absences->find($id);
        if (!$record) {
            return null;
        }
        return match ($actor['role_code']) {
            'supervisor' => (int) $record['submitted_by'] === (int) $actor['id'] ? $record : null,
            'staff' => (int) $record['staff_id'] === (int) $actor['id'] && $record['status'] !== 'pending' ? $record : null,
            default => $record,
        };
    }

    private static function id(mixed $value): int
    {
        return (int) filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    }

    private static function error(int $status, string $message): string
    {
        http_response_code($status);
        return View::render('error',['title'=>'Absence request unavailable','message'=>$message]);
    }
}
