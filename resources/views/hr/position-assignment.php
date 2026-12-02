<?php
use Dtrms\Services\EmployeeLeaveCalendar;
$employee=$data['employee']; $current=$data['current']; $verified=$data['verification']; $id=(int)$employee['id'];
$profile=[
    'Position'=>$current['name'] ?? ($employee['job_title'] ? $employee['job_title'] . ' (legacy title)' : 'Unassigned'),
    'Position category'=>$verified ? EmployeeLeaveCalendar::GRADES[$verified['grade']] : 'Pending HR Classification',
    'Department'=>$employee['department'] ?? 'Unassigned','Supervisor'=>$employee['supervisor'] ?? 'Unassigned','HOD'=>$employee['hod'] ?? 'Unassigned',
    'Annual leave entitlement'=>$data['annual']===null?'Pending HR Classification':$data['annual'] . ' working days',
    'Annual leave allowance'=>ngn_amount($verified['allowance_amount'] ?? null),
    'Casual leave entitlement'=>$data['casual']===null?'None':$data['casual'] . ' working days',
];
?>
<div class="report-heading"><div><h1><?= e($employee['name']) ?></h1><p class="intro"><?= e($employee['staff_id'] ?? 'Unassigned staff ID') ?></p></div>
    <div class="report-actions"><a href="/hr-manager/staff/edit?id=<?= $id ?>">Edit employee profile</a><a href="/hr-manager/positions">Position catalog</a></div>
</div>
<section class="card staff-panel"><h2>Current position and leave terms</h2>
    <dl class="report-facts"><?php foreach ($profile as $label=>$value): ?><div><dt><?= e($label) ?></dt><dd><?= e($value) ?></dd></div><?php endforeach; ?></dl>
</section>
<section class="card staff-panel">
    <h2>Assign a position</h2>
    <form method="get" action="/hr-manager/positions/assign" class="hr-filters">
        <input type="hidden" name="id" value="<?= $id ?>">
        <div class="form-field"><label for="assignment-date">Effective date</label><input id="assignment-date" name="effective_from" type="date" min="<?= e($data['today']) ?>" value="<?= e($data['date']) ?>" required></div>
        <button class="button button-secondary">Show positions for this date</button>
    </form>
    <form method="post" action="/hr-manager/positions/assign?id=<?= $id ?>&amp;effective_from=<?= e($data['date']) ?>">
        <?php require $directory . '/auth/csrf.php'; ?>
        <input type="hidden" name="effective_from" value="<?= e($data['date']) ?>">
        <p>Assignment takes effect on <?= e($data['date']) ?>.</p>
        <div class="form-field"><label for="assignment-position">Position</label><select id="assignment-position" name="position" required><option value="">Choose an active position</option>
            <?php foreach ($data['positions'] as $position): ?><option value="<?= (int)$position['id'] ?>"><?= e($position['name']) ?></option><?php endforeach; ?>
        </select></div>
        <div class="form-field"><label for="assignment-reason">Reason</label><textarea id="assignment-reason" name="reason" maxlength="500" required></textarea></div>
        <button class="button">Assign position</button>
    </form>
</section>
<section class="card staff-panel"><h2>Position assignment history</h2>
    <?php if (!$data['history']): ?><p>No managed positions have been assigned.</p><?php endif; ?>
    <div class="table-scroll" tabindex="0"><table class="hr-table"><thead><tr><th>Effective date</th><th>Position at assignment</th><th>Changed by</th><th>Recorded on</th><th>Reason</th></tr></thead>
        <tbody><?php foreach ($data['history'] as $row): ?><tr><td><?= e($row['effective_from']) ?></td><th scope="row"><?= e($row['name']) ?></th>
            <td><?= e($row['changer']) ?></td><td><?= e(report_timestamp($row['created_at'])) ?></td><td><?= e($row['reason']) ?></td></tr><?php endforeach; ?></tbody>
    </table></div>
</section>

<section class="card staff-panel">
    <h2>Verify leave classification</h2>
    <p>Assigning a managed position verifies the employee automatically. For a grade-only verification, enter the approved days and allowance.</p>
    <form method="post" action="/hr-manager/positions/verify?id=<?= $id ?>">
        <input type="hidden" name="csrf" value="<?= e($data['csrf']) ?>">
        <div class="form-field"><label for="verified-date">Effective date</label><input id="verified-date" name="effective_from" type="date" value="<?= e($data['today']) ?>" required></div>
        <div class="form-field"><label for="verified-grade">Grade for employees without a managed position</label><select id="verified-grade" name="grade"><option value="">Choose a grade</option>
            <?php foreach (EmployeeLeaveCalendar::GRADES as $code=>$label): ?><option value="<?= e($code) ?>"><?= e($label) ?></option><?php endforeach; ?>
        </select></div>
        <div class="form-field"><label for="verified-days">Approved annual days</label><input id="verified-days" name="annual_days" type="number" min="0" max="366"></div>
        <div class="form-field"><label for="verified-allowance">Approved allowance in naira</label><input id="verified-allowance" name="allowance_amount" inputmode="decimal"></div>
        <div class="form-field"><label for="verified-reason">Reason or evidence reference</label><textarea id="verified-reason" name="reason" maxlength="500" required></textarea></div>
        <button class="button">Verify classification</button>
    </form>
    <h3>Verification history</h3>
    <?php if (!$data['verifications']): ?><p>Pending HR Classification</p><?php endif; ?>
    <ul><?php foreach ($data['verifications'] as $entry): ?>
        <li><?= e($entry['effective_from']) ?> · <?= e(EmployeeLeaveCalendar::GRADES[$entry['grade']]) ?> · <?= (int)$entry['annual_days'] ?> days · <?= e(ngn_amount($entry['allowance_amount'])) ?> · <?= e($entry['verifier']) ?> · <?= e($entry['verified_at']) ?> · <?= e($entry['reason']) ?></li>
    <?php endforeach; ?></ul>
</section>

<section class="card staff-panel">
    <h2>Reconcile a finalized opening balance</h2>
    <p>Record the result from verified terms effective at opening. The original opening and leave transactions remain in the ledger.</p>
    <form method="post" action="/hr-manager/positions/reconcile-opening?id=<?= $id ?>">
        <?php require $directory . '/auth/csrf.php'; ?>
        <div class="form-field"><label for="opening-year">Leave year</label><input id="opening-year" name="leave_year" type="number" min="1900" max="<?= (int)substr($data['today'],0,4) ?>" required></div>
        <div class="form-field"><label for="opening-reason">Reason or evidence reference</label><textarea id="opening-reason" name="reason" maxlength="500" required></textarea></div>
        <button class="button">Record reconciliation</button>
    </form>
    <?php if ($data['reconciliations']): ?><ul><?php foreach ($data['reconciliations'] as $row): ?>
        <li><?= (int)$row['leave_year'] ?> · Original <?= e((string)($row['original_annual'] ?? 'unavailable')) ?> · Reconciled <?= (int)$row['reconciled_annual'] ?> · <?= e($row['reviewer']) ?> · <?= e($row['recorded_at']) ?> · <?= e($row['reason']) ?></li>
    <?php endforeach; ?></ul><?php endif; ?>
</section>
