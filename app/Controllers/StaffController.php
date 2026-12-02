<?php
declare(strict_types=1);

namespace Dtrms\Controllers;

use DateTimeImmutable;
use DomainException;
use Dtrms\Core\View;
use Dtrms\Models\PendingActions;
use Dtrms\Middleware\Access;
use Dtrms\Models\StaffReports;
use Dtrms\Models\WeeklySchedules;
use Dtrms\Services\WeeklyCompliance;
use Dtrms\Services\BrowserSession;
use Dtrms\Services\DailyReporting;

final class StaffController
{
    public function __construct(
        private PendingActions $pendingActions,
        private StaffReports $reports,
        private DailyReporting $reporting,
        private BrowserSession $browser,
        private WeeklySchedules $schedules,
        private array $workPolicy = []
    ) {
    }

    public function dashboard(array $actor): string
    {
        $staff = (int) $actor['id'];
        $month = new DateTimeImmutable('first day of this month');

        $start = $this->schedules->start();
        $weeks = [];
        $current = WeeklyCompliance::week(new DateTimeImmutable());
        foreach ([$current,$current->modify('+7 days')] as $week) {
            if ($week->format('Y-m-d') >= $start && $start !== '') {
                $schedule = $this->schedules->get($staff,$week->format('Y-m-d'));
                $status = $schedule['status'] ?? null;
                if ($week <= $current && empty($schedule['unlocked_at']) && in_array($status,WeeklySchedules::CONFIRMED,true)) {
                    $status = 'locked';
                }
                $weeks[] = ['week'=>$week,'schedule'=>$schedule,'status'=>$status];
            }
        }
        return $this->render($actor, 'dashboard', 'Staff dashboard', [
            'pendingActions' => $this->pendingActions->forDashboard($actor, 'staff'),
            'counts' => $this->reports->counts($staff),
            'weeks' => $weeks,
            'recent' => $this->reports->recent($staff),
            'month' => $month->format('F Y'),
            'attendance' => $this->reports->attendance(
                $staff, $month->format('Y-m-d'), $month->modify('+1 month')->format('Y-m-d')
            ),
        ]);
    }

    public function history(array $actor): string
    {
        $date = is_string($_GET['date'] ?? null) ? $_GET['date'] : '';
        $requested = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
        $status = array_key_exists($requested, StaffReports::STATUSES) ? $requested : '';
        $page = max(1, (int) filter_var($_GET['page'] ?? null, FILTER_VALIDATE_INT));
        $error = null;
        if ($date !== '' && !DailyReporting::validDate($date)) {
            $date = '';
            $error = 'Enter a valid date to search.';
            http_response_code(422);
        }

        return $this->render($actor, 'history', 'My reports', [
            'listing' => $this->reports->listing((int) $actor['id'], $date, $status, $page),
            'date' => $date, 'status' => $status === 'supervisor_approved' ? 'pending_hr' : $status,
            'statuses' => array_diff_key(StaffReports::STATUSES, ['supervisor_approved' => true]), 'error' => $error,
        ]);
    }

    public function details(array $actor): string
    {
        $staff = (int) $actor['id'];
        $id = self::requestedId();
        $report = $id ? $this->reports->find($staff, $id) : null;
        if (!$report) {
            return $this->missing();
        }

        return $this->render($actor, 'report', 'Report details', [
            'report' => $report, 'approvals' => $this->reports->approvals($staff, $id),
            'revisions' => $this->reports->revisions($staff, $id),
            'editable' => in_array($report['status'], DailyReporting::EDITABLE, true),
        ]);
    }

    public function form(array $actor): string
    {
        return $this->reportForm($actor);
    }

    public function save(array $actor): string
    {
        $id = self::requestedId();
        $staff = (int) $actor['id'];
        if (isset($_GET['id']) && (!$id || !$this->reports->find($staff, $id))) {
            return $this->missing();
        }

        $input = [];
        try {
            $action = $_POST['action'] ?? '';
            if (!in_array($action, ['draft', 'submit'], true)) {
                throw new DomainException('Choose to save or submit this report.');
            }
            foreach (['report_date', 'work_start_time', 'work_end_time', 'content', 'additional_information',
                'achievement', 'challenges', 'declared', 'lock_version'] as $field) {
                $value = $_POST[$field] ?? '';
                if (!is_string($value) || strlen($value) > 16000 || !mb_check_encoding($value, 'UTF-8')) {
                    throw new DomainException('One of the form values is invalid or too long.');
                }
                $input[$field] = trim($value);
            }

            $entryKey = $_POST['entry_key'] ?? '';
            $opened = is_string($entryKey) ? ($_SESSION['report_entry_times'][$entryKey] ?? null) : null;
            if ($id === null && $entryKey !== '' && $opened === null) {
                throw new DomainException('This report form has expired. Review the new entry time before saving.');
            }
            $saved = $this->reporting->save($staff, $id, $input, $action === 'submit', new DateTimeImmutable(),
                $opened);
            if (is_string($entryKey)) unset($_SESSION['report_entry_times'][$entryKey]);
            $_SESSION['staff_notice'] = $action === 'submit' ? 'Report sent to your supervisor.' : 'Report changes saved.';
            return Access::redirect('/staff/reports/view?id=' . $saved);
        } catch (DomainException $error) {
            http_response_code(422);
            return $this->reportForm($actor, $input, $error->getMessage());
        }
    }

    private function reportForm(array $actor, array $input = [], ?string $error = null): string
    {
        $id = self::requestedId();
        $staff = (int) $actor['id'];
        $report = $id ? $this->reports->find($staff, $id) : null;
        if (isset($_GET['id']) && !$report) {
            return $this->missing();
        }
        if ($report && !in_array($report['status'], DailyReporting::EDITABLE, true)) {
            http_response_code(409);
            return $this->render($actor, 'locked', 'Report locked', ['report' => $report]);
        }

        $profile = $this->reports->profile($staff);
        $today = new DateTimeImmutable('today', new \DateTimeZone('Africa/Lagos'));
        $returned = in_array($report['status'] ?? '', DailyReporting::RETURNED, true);
        $returnNote = null;
        if ($returned) {
            foreach ($this->reports->approvals($staff, $id) as $approval) {
                if ($approval['decision'] === 'returned') {
                    $returnNote = $approval;
                    break;
                }
            }
        }
        $entryKey = '';
        $opened = $report['entry_opened_at'] ?? null;
        if (!$report) {
            $entryKey = $error !== null && is_string($_POST['entry_key'] ?? null) ? $_POST['entry_key'] : '';
            $opened = $_SESSION['report_entry_times'][$entryKey] ?? null;
            if ($opened === null) {
                $entryKey = bin2hex(random_bytes(16));
                $opened = gmdate('Y-m-d H:i:s');
                $_SESSION['report_entry_times'] = array_slice($_SESSION['report_entry_times'] ?? [], -19, null, true);
                $_SESSION['report_entry_times'][$entryKey] = $opened;
            }
        }
        $fields = $input + ($report ?? []) + ['report_date' => $today->format('Y-m-d')];
        if ($returned) {
            $fields['report_date'] = $report['report_date'];
        }
        return $this->render($actor, 'form', $returned ? 'Correct returned report' : ($report ? 'Edit draft' : 'New daily report'), [
            'profile' => $profile,
            'profileReady' => !empty($profile['staff_code']) && !empty($profile['department_active']),
            'hasSupervisor' => $this->reports->hasSupervisor($staff),
            'fields' => $fields, 'dateLimit' => DailyReporting::dateLimit($profile, $today),
            'entryKey' => $entryKey, 'entryOpened' => $opened, 'report' => $report, 'returned' => $returned, 'returnNote' => $returnNote,
            'error' => $error, 'textLimit' => DailyReporting::TEXT_LIMIT, 'workPolicy' => $this->workPolicy,
        ]);
    }

    private static function requestedId(): ?int
    {
        return filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    private function render(array $actor, string $view, string $title, array $data = []): string
    {
        $message = $_SESSION['staff_notice'] ?? null;
        unset($_SESSION['staff_notice']);
        return View::render('staff/' . $view, $data + [
            'title' => $title, 'principal' => $actor, 'csrf' => $this->browser->csrf(), 'message' => $message, 'error' => null,
        ]);
    }

    private function missing(): string
    {
        http_response_code(404);
        return View::render('error', ['title' => 'Report unavailable', 'message' => 'This report could not be found.']);
    }
}
