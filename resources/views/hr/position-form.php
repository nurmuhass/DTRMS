<?php use Dtrms\Services\EmployeeLeaveCalendar; $position=$data['latest']; ?>
<div class="report-heading"><h1><?= e($data['title']) ?></h1><a href="/hr-manager/positions">Position catalog</a></div>
<form class="card staff-panel" method="post" action="/hr-manager/positions/edit<?= $data['id']?'?id=' . $data['id']:'' ?>">
    <?php require $directory . '/auth/csrf.php'; ?>
    <div class="hr-fields">
        <div class="form-field"><label for="position-name">Position name</label><input id="position-name" name="name" maxlength="120" value="<?= e($position['name'] ?? '') ?>" required></div>
        <div class="form-field"><label for="position-grade">Category</label><select id="position-grade" name="grade" required>
            <?php foreach (EmployeeLeaveCalendar::GRADES as $grade=>$label): ?><option value="<?= e($grade) ?>"<?= ($position['grade'] ?? 'junior')===$grade?' selected':'' ?>><?= e($label) ?></option><?php endforeach; ?>
        </select></div>
        <div class="form-field"><label for="position-days">Annual leave entitlement (working days)</label><input id="position-days" name="days" type="number" min="0" max="366" value="<?= (int)($position['annual_days'] ?? 10) ?>" required></div>
        <div class="form-field"><label for="position-amount">Annual leave allowance (NGN)</label><input id="position-amount" name="amount" type="number" min="0" max="999999999999.99" step="0.01" value="<?= e($position['allowance_amount'] ?? '0.00') ?>" required></div>
        <div class="form-field"><label for="position-active">Status from effective date</label><select id="position-active" name="active"><option value="1">Active</option>
            <option value="0"<?= $position && !$position['is_active']?' selected':'' ?>>Inactive</option></select></div>
        <div class="form-field"><label for="position-effective">Effective date</label><input id="position-effective" name="effective_from" type="date" min="<?= e($data['today']) ?>" value="<?= e($data['start']) ?>" required></div>
    </div>
    <div class="form-field"><label for="position-reason">Reason for change</label><textarea id="position-reason" name="reason" maxlength="500" required></textarea></div>
    <button class="button">Save position terms</button>
</form>
<?php if ($data['versions']): ?>
<section class="card staff-panel"><h2>Position history</h2>
    <div class="table-scroll" tabindex="0"><table class="hr-table">
        <thead><tr><th>Effective from</th><th>Position</th><th>Category</th><th>Days</th><th>Allowance</th><th>Status</th><th>Changed by</th><th>Reason</th></tr></thead>
        <tbody><?php foreach ($data['versions'] as $row): ?><tr>
            <td><?= e($row['effective_from']==='1000-01-01'?'Initial terms':$row['effective_from']) ?></td><th scope="row"><?= e($row['name']) ?></th>
            <td><?= e(EmployeeLeaveCalendar::GRADES[$row['grade']]) ?></td><td><?= (int)$row['annual_days'] ?></td><td><?= e(ngn_amount($row['allowance_amount'])) ?></td>
            <td><?= $row['is_active']?'Active':'Inactive' ?></td><td><?= e($row['changer'] ?? 'Installation') ?></td><td><?= e($row['reason']) ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
</section>
<?php endif; ?>
