<?php
declare(strict_types=1);

namespace Dtrms\Services;

use DomainException;
use Dtrms\Core\Database;
use Dtrms\Models\HrReviews;
use Dtrms\Models\Notifications;
use Dtrms\Models\UserAccount;
use PDO;
use PDOException;

final class HrApproval
{
    public function __construct(private PDO $db, private HrReviews $reviews, private Notifications $notifications)
    {
    }

    public function decide(int $actor, int $report, string $version, string $decision, string $comments): void
    {
        $known = $this->reviews->find($report);
        if (!$known) {
            throw new DomainException('This report is unavailable for HR review.', 404);
        }
        $comments = ApprovalDecision::comments($decision, $comments);

        try {
            Database::transaction($this->db, function () use ($actor, $report, $version, $decision, $comments, $known): void {
                $staff = (int) $known['staff_id'];
                $current = $this->reviews->lock($staff, $report);
                if ($actor === $staff || !$this->reviews->canDecide($actor)) {
                    throw new DomainException('You do not have permission to decide this report.', 403);
                }
                if (!$current || !in_array($current['status'], HrReviews::PENDING, true)
                    || (string) $current['lock_version'] !== $version) {
                    throw new DomainException('This report changed or is no longer awaiting HR review. Reload it before taking action.', 409);
                }
                $revision = $this->reviews->awaitingRevision($report);
                if (!$revision) {
                    throw new DomainException('The current submission needs a supervisor approval before HR can decide it.', 409);
                }

                $approved = $decision === 'approved';
                $status = $approved ? 'hr_approved' : 'returned_by_hr';
                ApprovalDecision::record($this->db, $report, $revision, $actor, 'hr', $decision, $comments, $status);
                $this->notifications->publish($staff, $approved ? 'report_hr_approved' : 'report_returned_by_hr', $report, (string) $revision);
                (new UserAccount($this->db))->audit(
                    $approved ? 'hr_report_approved' : 'hr_report_returned', $actor, $staff, 'daily_report', $report,
                    ['revision' => $revision, 'status' => $status]
                );
            });
        } catch (PDOException $error) {
            ApprovalDecision::translateConflict($error);
        }
    }
    public function correctEntry(int $actor, int $report, mixed $input, mixed $reason): void
    {
        $known = $this->reviews->find($report);
        if (!$known || (int) $known['staff_id'] === $actor) {
            throw new DomainException('This report is unavailable for correction.', 404);
        }
        if (!is_string($input) || !is_string($reason) || strlen($reason) > 16000) {
            throw new DomainException('Choose a valid entry date and time and supply a reason.', 422);
        }
        $reason = ApprovalDecision::comments('returned',$reason);
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $input, new \DateTimeZone('Africa/Lagos'));
        if (!$time || $time->format('Y-m-d\TH:i') !== $input || $time > new \DateTimeImmutable()) {
            throw new DomainException('Choose a valid entry date and time up to the present.', 422);
        }
        $utc = $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        Database::transaction($this->db,function () use ($actor,$report,$known,$utc,$reason): void {
            $staff = (int) $known['staff_id'];
            $current = $this->reviews->lock($staff,$report);
            if (!$current || !$current['entry_opened_at'] || !$this->reviews->canDecide($actor)) {
                throw new DomainException('This entry time cannot be corrected.', 403);
            }
            $minutes = match (true) {
                !empty($current['work_ended_at']) => DailyReporting::duration($utc, $current['work_ended_at'], $current['report_date']),
                $current['submission_timing'] === 'backdated' && empty($current['work_start_time']) && !empty($current['work_end_time'])
                    => DailyReporting::historicalDuration($utc, $current['work_end_time'], $current['report_date']),
                default => $current['working_minutes'],
            };
            $update = $this->db->prepare('UPDATE daily_reports SET entry_corrected_at=?,working_minutes=?,lock_version=lock_version+1 WHERE id=?');
            $update->execute([$utc,$minutes,$report]);
            (new UserAccount($this->db))->audit('report_entry_time_corrected',$actor,$staff,'daily_report',$report,[
                'original'=>$current['entry_opened_at'],'previous'=>$current['entry_corrected_at'] ?? $current['entry_opened_at'],
                'new'=>$utc,'reason'=>$reason,'previous_minutes'=>$current['working_minutes'],'new_minutes'=>$minutes,
            ]);
        });
    }
}
