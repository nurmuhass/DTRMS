<?php
declare(strict_types=1);

namespace Dtrms\Controllers;

use DateTimeImmutable;
use DomainException;
use Dtrms\Models\SubmissionMonitoring;
use Dtrms\Services\DailyReporting;
use Dtrms\Services\MonitoringFilters;
use Dtrms\Services\WeeklyCompliance;

final class DutyScheduleOverview
{
    public function __construct(private SubmissionMonitoring $monitor)
    {
    }

    public function forDashboard(array $actor, string $path): ?array
    {
        $individual = WeeklyScheduleController::managementPath($actor);
        if ($individual === null) {
            return null;
        }
        $hr = $actor['role_code'] !== 'supervisor';
        $supervisor = $hr ? null : (int) $actor['id'];
        $title = $hr ? 'Departmental Staff Duty Schedule' : 'Departmental Weekly Schedule';
        $now = new DateTimeImmutable();
        $today = $now->format('Y-m-d');
        $current = WeeklyCompliance::week($now);
        $error = null;
        try {
            $date = $hr && ($_GET['duty_mode'] ?? '') !== 'week' ? ($_GET['duty_date'] ?? '') : '';
            if (!is_string($date) || ($date !== '' && !DailyReporting::validDate($date))) {
                throw new DomainException('Choose a valid duty date.');
            }
            if ($hr && ($_GET['duty_mode'] ?? '') === 'date' && $date === '') {
                throw new DomainException('Choose a duty date.');
            }
            $week = MonitoringFilters::period(['week' => $date !== ''
                ? (new DateTimeImmutable($date))->format('o-\WW') : ($_GET['duty_week'] ?? $current->format('o-\WW'))], $now)['from'];
            $staff = self::id('duty_staff');
            $department = $hr ? self::id('duty_department') : 0;
            $statuses = ['' => 'All schedules', 'submitted' => 'Submitted', 'missing' => 'Schedule missing', 'legacy' => 'Fixed schedule'];
            $status = $_GET['duty_status'] ?? '';
            $filters = ['' => 'All staff', 'today' => 'Scheduled for today', 'leave' => 'On approved leave today',
                'absence' => 'Approved absence in selected period'];
            $filter = $_GET['duty_filter'] ?? '';
            if (!is_string($status) || !isset($statuses[$status]) || !is_string($filter) || !isset($filters[$filter])) {
                throw new DomainException('Choose a valid schedule filter.');
            }
        } catch (DomainException $invalid) {
            http_response_code(422);
            $error = $invalid->getMessage();
            return compact('title', 'path', 'error');
        }

        $rangeStart = $date === '' ? $week : new DateTimeImmutable($date);
        $rangeEnd = $date === '' ? $week->modify('+6 days') : $rangeStart;
        $dates = [];
        for ($day = $rangeStart; $day <= $rangeEnd; $day = $day->modify('+1 day')) {
            $dates[$day->format('Y-m-d')] = $day->format('D j M');
        }
        $people = [];
        foreach ($this->monitor->dutySchedule($supervisor, $department, $staff, $rangeStart, $rangeEnd, $now) as $row) {
            $id = (int) $row['user_id'];
            if (!isset($people[$id])) {
                $people[$id] = $row + ['days' => []];
            }
            $people[$id]['days'][$row['work_date']] = $row;
        }
        $people = array_values(array_filter($people, static function (array $person) use ($status, $filter, $today): bool {
            $day = $person['days'][$today] ?? [];
            return ($status === '' || $person['schedule_status'] === $status) && match ($filter) {
                'today' => !empty($day['scheduled']) && !$day['on_leave'] && !$day['approved_absence'],
                'leave' => (bool) $person['leave_today'],
                'absence' => in_array(1, array_map('intval', array_column($person['days'], 'approved_absence')), true),
                default => true,
            };
        }));
        $total = count($people);
        $pageSize = 12;
        $pages = max(1, (int) ceil($total / $pageSize));
        $page = min($pages, max(1, (int) filter_var($_GET['duty_page'] ?? null, FILTER_VALIDATE_INT)));
        $people = array_slice($people, ($page - 1) * $pageSize, $pageSize);
        $options = $this->monitor->dutyOptions($supervisor);
        $departments = $hr ? $this->monitor->dutyDepartments() : [];
        $query = ['duty_week' => $week->format('o-\WW'), 'duty_date' => $date, 'duty_department' => $department,
            'duty_staff' => $staff, 'duty_status' => $status, 'duty_filter' => $filter];

        return compact('title', 'path', 'individual', 'hr', 'error', 'people', 'options', 'departments', 'date', 'dates',
            'week', 'current', 'today', 'query', 'statuses', 'filters', 'status', 'filter', 'department', 'staff', 'total', 'page', 'pages');
    }

    private static function id(string $key): int
    {
        $value = $_GET[$key] ?? '';
        if ($value === '' || $value === '0') {
            return 0;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new DomainException('Choose a valid staff member or department.');
        }
        return $id;
    }
}
