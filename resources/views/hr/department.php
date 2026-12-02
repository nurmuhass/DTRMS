<?php
$department = $data['department'];
$id = (int) ($department['id'] ?? 0);
$values = $data['values'];
?>
<div class="hr-heading">
    <h1><?= e($data['title']) ?></h1>
    <?php if ($department): ?><a href="/hr-manager/staff?department=<?= $id ?>">View department staff</a><?php endif; ?>
</div>
<form action="/hr-manager/departments/edit<?= $id ? '?id=' . $id : '' ?>" method="post" class="card hr-form">
    <?php require $directory . '/auth/csrf.php'; ?>
    <div class="form-field">
        <label for="code">Department code</label>
        <input id="code" name="code" value="<?= e($values['code'] ?? '') ?>" maxlength="40" required>
    </div>
    <div class="form-field">
        <label for="name">Department name</label>
        <input id="name" name="name" value="<?= e($values['name'] ?? '') ?>" maxlength="150" required>
    </div>
    <?php if ($department): ?>
        <div class="form-field">
            <label for="hod_id">Head of department</label>
            <select id="hod_id" name="hod_id">
                <option value="">Unassigned</option>
                <?php foreach ($data['hodOptions'] as $candidate): ?>
                    <option value="<?= (int) $candidate['id'] ?>"<?= (int) ($values['hod_id'] ?? 0) === (int) $candidate['id'] ? ' selected' : '' ?>><?= e($candidate['name']) ?><?= $candidate['staff_id'] ? ' · ' . e($candidate['staff_id']) : '' ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>
    <div class="hr-actions"><button class="button">Save department</button><a href="/hr-manager/departments">Cancel</a></div>
</form>
<?php if ($department): ?>
    <?php $action = $department['is_active'] ? 'Deactivate' : 'Activate'; ?>
    <section class="card hr-form">
        <h2>Department status</h2>
        <p><?= $department['is_active'] ? 'Active' : 'Inactive' ?></p>
        <form action="/hr-manager/departments/status?id=<?= $id ?>" method="post" data-confirm="<?= e($action . ' this department?') ?>">
            <?php require $directory . '/auth/csrf.php'; ?>
            <input type="hidden" name="operation" value="<?= strtolower($action) ?>">
            <button class="button button-secondary"><?= $action ?> department</button>
        </form>
    </section>
<?php endif; ?>

<?php if ($department): ?>
<section class="card staff-panel">
    <h2>Department supervisors</h2>
    <?php if ($department['is_active']): ?>
    <form method="post" action="/hr-manager/departments/supervision?id=<?= $id ?>">
        <?php require $directory . '/auth/csrf.php'; ?>
        <div class="form-field"><label for="department-supervisor">Supervisor</label>
            <select id="department-supervisor" name="supervisor_id" required>
                <option value="">Select a supervisor</option>
                <?php foreach ($data['supervisors'] as $candidate): ?>
                    <option value="<?= (int) $candidate['id'] ?>"><?= e($candidate['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-field"><label for="assignment-role">Assignment</label>
            <select id="assignment-role" name="assignment_role">
                <option value="primary">Set primary supervisor</option>
                <option value="backup">Assign as backup</option>
                <option value="remove">End assignment</option>
            </select>
        </div>
        <button class="button">Save supervisor assignment</button>
    </form>
    <?php endif; ?>
    <h3>Current and previous assignments</h3>
    <ul class="report-activity">
        <?php foreach ($data['supervisionHistory'] as $assignment): ?>
            <li>
                <strong><?= e($assignment['name']) ?> · <?= e(ucfirst($assignment['assignment_role'])) ?></strong>
                <span><?= e(report_timestamp($assignment['started_at'])) ?> to <?= e($assignment['ended_at'] ? report_timestamp($assignment['ended_at']) : 'Present') ?></span>
                <?php if (!$assignment['ended_at'] && $department['is_active']): ?>
                    <form method="post" action="/hr-manager/departments/supervision?id=<?= $id ?>">
                        <?php require $directory . '/auth/csrf.php'; ?>
                        <input type="hidden" name="supervisor_id" value="<?= (int) $assignment['supervisor_id'] ?>">
                        <button class="button button-secondary" name="assignment_role" value="remove">End assignment</button>
                    </form>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        <?php if (!$data['supervisionHistory']): ?><li>No department supervisors assigned.</li><?php endif; ?>
    </ul>
</section>
<?php endif; ?>
