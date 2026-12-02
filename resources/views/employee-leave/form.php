<?php
$person = $data['person'];
$fields = $data['fields'];
$value = static fn (string $key): string => is_string($fields[$key] ?? null) ? $fields[$key] : '';
?>
<?php if ($data['error']): ?><p class="alert" role="alert"><?= e($data['error']) ?></p><?php endif; ?>
<div class="report-heading"><h1><?= e($data['title']) ?></h1><a href="/leave">Back to leave management</a></div>
<section class="card staff-panel">
    <dl class="report-facts">
        <?php foreach (['Employee'=>$person['name'],'Current position'=>$person['position']['name'] ?? $person['job_title'],'Department'=>$person['department'],
            'Supervisor'=>$person['supervisor_name'],'Application date'=>date('Y-m-d')] as $label=>$fact): ?>
            <div><dt><?= e($label) ?></dt><dd><?= e($fact ?? 'Unassigned') ?></dd></div>
        <?php endforeach; ?>
    </dl>
    <form action="/leave/apply<?= $data['id']?'?id=' . $data['id']:'' ?>" method="post" enctype="multipart/form-data" data-employee-leave>
        <?php require $directory . '/auth/csrf.php'; ?>
        <?php if ($data['request']): ?><input type="hidden" name="version" value="<?= (int)$data['request']['version'] ?>"><?php endif; ?>
        <div class="hr-filters">
            <div class="form-field"><label for="leave-type">Leave type</label>
                <select id="leave-type" name="type" required><option value="">Choose a leave type</option>
                    <?php foreach ($data['policies'] as $code=>$policy): ?>
                        <option value="<?= e($code) ?>" data-document-required="<?= (int)$policy['document_required'] ?>"<?= $value('type')===$code?' selected':'' ?>><?= e($policy['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-field"><label for="leave-start">Start date</label><input type="date" id="leave-start" name="start_date" value="<?= e($value('start_date')) ?>" required></div>
            <div class="form-field"><label for="leave-end">End date</label><input type="date" id="leave-end" name="end_date" value="<?= e($value('end_date')) ?>" required></div>
        </div>
        <p class="intro">Working days exclude weekends and applicable public holidays.</p>
        <p><output aria-live="polite" data-leave-days>Choose a leave type and dates to calculate working days.</output></p>
        <div class="form-field"><label for="leave-location">Location during leave</label><input id="leave-location" name="location" maxlength="200" value="<?= e($value('location')) ?>" required></div>
        <div class="form-field"><label for="leave-contact">Contact number during leave</label><input id="leave-contact" name="contact" type="tel" maxlength="50" value="<?= e($value('contact')) ?>" required></div>
        <div class="form-field"><label for="leave-reason">Reason</label><textarea id="leave-reason" name="reason" maxlength="2000" required><?= e($value('reason')) ?></textarea></div>
        <div class="form-field"><label for="leave-additional">Additional information (optional)</label><textarea id="leave-additional" name="additional" maxlength="2000"><?= e($value('additional')) ?></textarea></div>
        <div class="form-field"><label for="leave-document">Supporting document</label>
            <input id="leave-document" name="document" type="file" accept=".pdf,.png,.jpg,.jpeg" data-existing-document="<?= empty($data['request']['attachment_path'])?'0':'1' ?>">
            <small>PDF, PNG, or JPEG, up to 5 MB.<?= !empty($data['request']['attachment_path'])?' The current attachment is kept unless you upload another.':'' ?></small>
        </div>
        <label><input type="checkbox" name="confirmed" value="1" required> I have reviewed the dates and details of this application.</label>
        <div class="report-actions"><button class="button" type="submit" data-confirm="Submit this leave application for review?">Submit application</button></div>
    </form>
</section>
