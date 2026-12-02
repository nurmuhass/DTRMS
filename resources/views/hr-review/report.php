<?php $report = $data['report']; $status = $report['status']; ?>
<div class="report-heading">
    <div><h1>HR report review</h1><p class="intro"><?= e(report_reference($report)) ?> · <?= e($report['reporter_name'] ?? $report['staff_name']) ?></p></div>
    <div class="report-actions">
        <?php require $directory . '/staff/status.php'; ?>
        <?php if (\Dtrms\Services\ReportingAccess::exports($data['principal'])): ?>
            <?php $exportId = (int) $report['id']; require $directory . '/analytics/export-links.php'; ?>
        <?php endif; ?>
    </div>
</div>
<?php if ($report['supervised_revision']): ?>
<section class="card staff-panel">
    <h2>Supervisor approval</h2>
    <dl class="report-facts">
        <div><dt>Supervisor</dt><dd><?= e($report['supervisor_name']) ?></dd></div>
        <div><dt>Approved at</dt><dd><?= e(report_timestamp($report['supervisor_approved_at'])) ?></dd></div>
        <div><dt>Submission</dt><dd><?= (int) $report['supervised_revision'] ?></dd></div>
    </dl>
    <h3>Supervisor comments</h3>
    <p class="report-text"><?= e($report['supervisor_comments'] ?? 'No comment provided.') ?></p>
</section>
<?php endif; ?>
<div class="review-layout">
<section class="card staff-panel">
    <h2><?= $report['supervised_revision'] ? 'Supervisor-approved submission' : 'Submission with a supervisor note' ?></h2>
    <p class="intro">The entry time records when the report was opened. The system records same-day end times at submission. Staff enter both historical work times.</p>
    <?php
    $fields = ($data['revisions'][0]['fields'] ?? ['content' => $report['content']]) + ['report_date' => $report['report_date']];
    $fields['entry_opened_at'] = $report['entry_opened_at'];
    $fields['created_at'] = $report['created_at'];
    $fields['submitted_at'] = $data['revisions'][0]['submitted_at'] ?? $report['submitted_at'];
    if (!empty($report['entry_corrected_at'])) {
        $fields['working_minutes'] = $report['working_minutes'];
    }
    $fields['entry_corrected_at'] = $report['entry_corrected_at'];
    require $directory . '/staff/report-fields.php';
    ?>
</section>
<?php if ($data['canDecide']): ?>
    <section class="card staff-panel review-decision">
        <h2>HR decision</h2>
        <form action="/hr/reports/view?id=<?= (int) $report['id'] ?>" method="post">
            <?php require $directory . '/auth/csrf.php'; ?>
            <input type="hidden" name="lock_version" value="<?= (int) $report['lock_version'] ?>">
            <div class="form-field">
                <label for="comments">HR comments</label>
                <textarea id="comments" name="comments" rows="5" maxlength="<?= (int) $data['commentLimit'] ?>" aria-describedby="hr-comment-hint"><?= e($data['comments']) ?></textarea>
                <small id="hr-comment-hint">A correction reason is required when returning a report.</small>
            </div>
            <div class="report-actions">
                <button class="button" name="decision" value="approved" data-confirm="Record final HR approval for this submission?">Approve report</button>
                <button class="button button-secondary" name="decision" value="returned" data-confirm="Return this submission to the staff member for correction?">Return for correction</button>
            </div>
        </form>
    </section>
<?php endif; ?>
</div>
<?php if ($data['canCorrectEntry']): ?>
<section class="card staff-panel">
    <h2>Correct displayed entry time</h2>
    <p class="intro">The original server timestamp remains in the record.</p>
    <form method="post" action="/hr/reports/entry-time?id=<?= (int) $report['id'] ?>">
        <?php require $directory . '/auth/csrf.php'; ?>
        <div class="form-field"><label for="entry-time">Corrected entry date and time (<?= e(date_default_timezone_get()) ?>)</label>
            <input type="datetime-local" id="entry-time" name="entry_time" required></div>
        <div class="form-field"><label for="entry-reason">Reason for correction</label>
            <textarea id="entry-reason" name="reason" maxlength="4000" required></textarea></div>
        <button class="button button-secondary">Record correction</button>
    </form>
</section>
<?php endif; ?>
<?php if ($data['entryCorrections']): ?>
<section class="card staff-panel">
    <h2>Entry time correction history</h2>
    <ul class="report-activity">
        <?php foreach ($data['entryCorrections'] as $correction): $change = json_decode($correction['metadata'],true); ?>
            <li><strong><?= e($correction['name']) ?> · <?= e(report_timestamp($correction['created_at'])) ?></strong>
                <span><?= e(report_timestamp($change['previous'])) ?> to <?= e(report_timestamp($change['new'])) ?></span>
                <p class="report-text"><?= e($change['reason']) ?></p></li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>
<?php require $directory . '/report-review-history.php'; ?>
