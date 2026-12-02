<div class="report-heading"><h1>Employee leave balances</h1><a href="/leave/review">Back to leave review</a></div>
<form action="/leave/balances" method="get" class="hr-filters">
    <div class="form-field"><label for="register-dept">Department</label><select id="register-dept" name="department"><option value="">All departments</option>
        <?php foreach ($data['departments'] as $dept): ?><option value="<?= (int)$dept['id'] ?>"<?= (int)$dept['id']===$data['department']?' selected':'' ?>><?= e($dept['name']) ?></option><?php endforeach; ?>
    </select></div>
    <div class="form-field"><label for="register-year">Entitlement year</label><input id="register-year" type="number" name="year" min="1900" max="9999" value="<?= (int)$data['year'] ?>" required></div>
    <button class="button">Show balances</button>
</form>
<section class="card staff-panel">
    <div class="table-scroll" tabindex="0"><table class="hr-table">
        <thead><tr><th>Employee</th><th>Department</th><th>Leave type</th><th>Entitlement</th><th>Approved</th><th>Reserved</th><th>Available</th></tr></thead>
        <tbody><?php foreach ($data['rows'] as $row): foreach ($row['balances'] as $label=>$balance): ?>
            <tr><th scope="row"><?= e($row['name']) ?><small><?= e($row['staff_id'] ?? '—') ?></small></th><td><?= e($row['department']) ?></td>
                <td><?= e($label) ?></td>
                <?php foreach (['entitlement','taken','pending','remaining'] as $key): ?><td><?= ($key==='entitlement' && !empty($balance['classification_pending'])) ? 'Pending HR Classification' : ($balance[$key]===null?'—':(int)$balance[$key]) ?></td><?php endforeach; ?>
            </tr>
        <?php endforeach; endforeach; ?></tbody>
    </table></div>
    <?php if (!$data['rows']): ?><p>No active employees match this department.</p><?php endif; ?>
    <?php $pageLink = static fn (int $page): string => '/leave/balances?' . http_build_query(['department'=>$data['department'],'year'=>$data['year'],'page'=>$page]); ?>
    <nav class="hr-pagination report-actions" aria-label="Leave balance pages">
        <?php if ($data['page']>1): ?><a href="<?= e($pageLink($data['page']-1)) ?>">Previous page</a><?php endif; ?>
        <?php if ($data['hasNext']): ?><a href="<?= e($pageLink($data['page']+1)) ?>">Next page</a><?php endif; ?>
    </nav>
</section>
