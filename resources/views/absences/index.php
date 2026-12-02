<?php
$record = $data['record'];
$status = ['pending'=>'Pending HR review','approved'=>'Approved','rejected'=>'Rejected','cancelled'=>'Cancelled'];
$path = '/absences' . ($record ? '?id=' . (int) $record['id'] : '');
?>
<div class="report-heading"><h1>Scheduled-day absences</h1>
    <?php if ($record): ?><a class="button button-secondary" href="/absences">All absence requests</a><?php endif; ?>
</div>
<?php if ($data['error']): ?><p class="alert" role="alert"><?= e($data['error']) ?></p><?php endif; ?>
<?php if ($data['canEdit'] || (!$record && $data['supervisor'] && $data['roster'])): ?>
<section class="card staff-panel">
    <h2><?= $record ? 'Edit pending request' : 'Notify HR of an absence' ?></h2>
    <form method="post" action="<?= e($path) ?>">
        <?php require $directory . '/auth/csrf.php'; ?>
        <?php if (!$record): ?>
            <div class="form-field"><label for="absence-staff">Assigned staff member</label>
                <select id="absence-staff" name="staff" required><option value="">Select staff</option>
                    <?php foreach ($data['roster'] as $person): ?>
                        <option value="<?= (int) $person['id'] ?>"<?= (string) $person['id'] === ($_POST['staff'] ?? '') ? ' selected' : '' ?>><?= e($person['name'] . ' · ' . $person['staff_id']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <div class="form-field"><label for="absence-date">Scheduled date</label>
            <input type="date" id="absence-date" name="date" required value="<?= e(is_string($_POST['date'] ?? null) ? $_POST['date'] : ($record['scheduled_date'] ?? '')) ?>">
        </div>
        <div class="form-field"><label for="absence-reason">Reason</label>
            <input id="absence-reason" name="reason" maxlength="500" required value="<?= e(is_string($_POST['reason'] ?? null) ? $_POST['reason'] : ($record['reason'] ?? '')) ?>">
        </div>
        <div class="form-field"><label for="absence-note">Supporting note (optional)</label>
            <textarea id="absence-note" name="note" maxlength="2000"><?= e(is_string($_POST['note'] ?? null) ? $_POST['note'] : ($record['supervisor_note'] ?? '')) ?></textarea>
        </div>
        <button class="button" name="action" value="save"><?= $record ? 'Save changes' : 'Send to HR' ?></button>
    </form>
</section>
<?php endif; ?>
<?php if (!$record && $data['supervisor'] && !$data['roster']): ?>
    <p class="empty-state">There are no active staff assigned to you.</p>
<?php endif; ?>
<?php if ($record): ?>
<section class="card staff-panel">
    <h2><?= e($record['name'] . ' · ' . $record['staff_code']) ?></h2>
    <dl>
        <dt>Department</dt><dd><?= e($record['department']) ?></dd>
        <dt>Scheduled date</dt><dd><?= e($record['scheduled_date']) ?></dd>
        <dt>Status</dt><dd><?= e($status[$record['status']]) ?></dd>
        <dt>Reason</dt><dd><?= e($record['reason']) ?></dd>
        <dt>Supervisor note</dt><dd><?= e($record['supervisor_note'] ?: 'None') ?></dd>
        <dt>Submitted by</dt><dd><?= e($record['supervisor'] . ' · ' . report_timestamp($record['created_at'])) ?></dd>
        <?php if ($record['decided_at']): ?>
            <dt>Decision</dt><dd><?= e(($record['reviewer'] ?? $record['supervisor']) . ' · ' . report_timestamp($record['decided_at'])) ?></dd>
            <dt>HR comments</dt><dd><?= e($record['hr_comments'] ?: 'None') ?></dd>
        <?php endif; ?>
    </dl>
    <?php if ($record['conflict_report_id']): ?>
        <p class="alert"><?= $record['conflict_reviewed_at'] ? 'Report conflict reviewed.' : 'Report conflict requires HR review.' ?>
            The submitted report takes precedence over the absence exemption.
            <?php if ($data['canDecide']): ?><a href="/hr/reports/view?id=<?= (int) $record['conflict_report_id'] ?>">Open report</a><?php endif; ?>
        </p>
    <?php endif; ?>
</section>
<?php if ($data['summary']): $summary = $data['summary']; ?>
<section class="card staff-panel">
    <h2>Week of <?= e($data['week']->format('d M Y')) ?></h2>
    <p>Scheduled dates <?= e($data['scheduleDates'] ?: 'None recorded') ?></p>
    <p>Status <?= e(\Dtrms\Models\SubmissionMonitoring::STATES[$summary['compliance_status']]) ?></p>
    <p>Expected <?= (int) $summary['expected'] ?> · Submitted <?= (int) $summary['submitted'] ?> · Outstanding <?= (int) $summary['outstanding'] ?> ·
        Compliance <?= $summary['percentage'] === null ? 'N/A' : e((string) $summary['percentage']) . '%' ?></p>
</section>
<?php endif; ?>
<?php if (($data['canDecide'] && in_array($record['status'],['pending','approved'],true)) || ($data['supervisor'] && $record['status'] === 'pending')): ?>
<section class="card staff-panel">
    <h2><?= $data['canDecide'] ? 'HR decision' : 'Cancel request' ?></h2>
    <form method="post" action="<?= e($path) ?>">
        <?php require $directory . '/auth/csrf.php'; ?>
        <div class="form-field"><label for="absence-comment">Decision comment</label>
            <textarea id="absence-comment" name="comment" maxlength="2000" aria-describedby="absence-comment-help"></textarea>
            <small id="absence-comment-help">Required for rejection, cancellation, and conflict review.</small>
        </div>
        <div class="report-actions">
            <?php if ($data['canDecide'] && $record['status'] === 'pending'): ?>
                <button class="button" name="action" value="approve">Approve</button>
                <button class="button button-secondary" name="action" value="reject">Reject</button>
            <?php endif; ?>
            <?php if ($data['canDecide'] && $record['status'] === 'approved' && $record['conflict_report_id'] && !$record['conflict_reviewed_at']): ?>
                <button class="button" name="action" value="acknowledge">Mark conflict reviewed</button>
            <?php endif; ?>
            <button class="button button-secondary" name="action" value="cancel">Cancel request</button>
        </div>
    </form>
</section>
<?php endif; ?>
<section class="card staff-panel">
    <h2>Request history</h2>
    <ul class="report-activity">
    <?php foreach ($data['history'] as $entry): $metadata = json_decode($entry['metadata'] ?? '{}',true); ?>
        <li><strong><?= e(ucfirst(str_replace('_',' ',$entry['event']))) ?></strong>
            <span><?= e(($entry['name'] ?? '') . ' · ' . report_timestamp($entry['created_at'])) ?></span>
            <?php if (!empty($metadata['before']['reason'])): ?>
                <p>Previous request: <?= e($metadata['before']['scheduled_date'] . ' · ' . $metadata['before']['reason']) ?></p>
                <?php if ($metadata['before']['supervisor_note'] !== ''): ?><p><?= e($metadata['before']['supervisor_note']) ?></p><?php endif; ?>
            <?php endif; ?>
            <?php if (!empty($metadata['comment'])): ?><p><?= e($metadata['comment']) ?></p><?php endif; ?>
        </li>
    <?php endforeach; ?>
    </ul>
</section>
<?php else: ?>
<div class="table-scroll" role="region" tabindex="0" aria-label="Absence requests">
    <table class="hr-table"><thead><tr><th scope="col">Staff member</th><th scope="col">Scheduled date</th><th scope="col">Status</th></tr></thead>
        <tbody>
            <?php foreach ($data['listing']['rows'] as $row): ?>
                <tr><th scope="row"><a href="/absences?id=<?= (int) $row['id'] ?>"><?= e($row['name']) ?></a></th>
                    <td><?= e($row['scheduled_date']) ?></td><td><?= e($status[$row['status']]) ?>
                    <?php if ($row['status'] === 'approved' && $row['conflict_report_id'] && !$row['conflict_reviewed_at']): ?>
                        <br><small>Report conflict</small>
                    <?php endif; ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$data['listing']['rows']): ?><tr><td colspan="3">No absence requests yet.</td></tr><?php endif; ?>
        </tbody>
    </table>
</div>
<?php $listing = $data['listing']; $listPath = '/absences'; $listFilters = []; require $directory . '/results-pagination.php'; ?>
<?php endif; ?>
