<dl class="report-facts">
    <?php foreach (['reporter_name' => 'Staff name', 'reporter_staff_code' => 'Staff ID', 'department_name_snapshot' => 'Department', 'report_date' => 'Date of report'] as $key => $label): ?>
        <div><dt><?= e($label) ?></dt><dd><?= e($fields[$key] ?? '—') ?></dd></div>
    <?php endforeach; ?>
    <?php $opened = $fields['entry_opened_at'] ?? null;
        $manual = ($fields['submission_timing'] ?? '')==='backdated' && empty($fields['work_ended_at']); ?>
    <?php if ($timing = report_timing_label($fields)): ?><div><dt>Submission timing</dt><dd><?= e($timing) ?></dd></div><?php endif; ?>
    <?php if ($manual): ?>
        <div><dt>Historical Time Started Work (staff-entered)</dt><dd><?= e(report_clock($fields['work_start_time'] ?? null) ?: 'Unavailable') ?></dd></div>
        <div><dt>Report opened (system-recorded)</dt><dd><?= e(report_timestamp($opened)) ?></dd></div>
    <?php else: ?>
        <div><dt>Time started work (system-recorded entry)</dt><dd><?= e(report_timestamp($fields['entry_corrected_at'] ?? $opened)) ?></dd></div>
        <?php if (!empty($fields['entry_corrected_at'])): ?><div><dt>Original entry time</dt><dd><?= e(report_timestamp($opened)) ?></dd></div><?php endif; ?>
    <?php endif; ?>
    <div><dt><?= $manual?'Historical Time Ended (staff-entered)':'Time ended (' . (empty($fields['work_ended_at'])?'staff-entered':'system-recorded') . ')' ?></dt><dd><?= e(report_clock($fields['work_end_time'] ?? null) ?: '—') ?></dd></div>
    <?php if (!empty($fields['created_at'])): ?><div><dt>Report created</dt><dd><?= e(report_timestamp($fields['created_at'])) ?></dd></div><?php endif; ?>
    <?php if (!empty($fields['submitted_at'])): ?><div><dt>Actual submission time</dt><dd><?= e(report_timestamp($fields['submitted_at'])) ?></dd></div><?php endif; ?>
    <div><dt>Recorded work duration</dt><dd><?= isset($fields['working_minutes']) ? e(recorded_work_duration((int) $fields['working_minutes'])) : 'Unavailable' ?><?= !empty($fields['overnight']) ? ' · Overnight' : '' ?></dd></div>
    <div><dt>Declaration</dt><dd><?= isset($fields['declared']) ? ($fields['declared'] ? 'Confirmed' : 'Awaiting confirmation') : '—' ?></dd></div>
</dl>
<?php foreach (['content' => 'Work description', 'achievement' => 'Key achievement of the day', 'challenges' => 'Challenges encountered', 'additional_information' => 'Additional information'] as $key => $label): ?>
    <div class="report-note">
        <h3><?= e($label) ?></h3>
        <p class="report-text"><?= e(($fields[$key] ?? '') !== '' ? $fields[$key] : '—') ?></p>
    </div>
<?php endforeach; ?>
