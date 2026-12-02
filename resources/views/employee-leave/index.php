<?php use Dtrms\Services\EmployeeLeave; ?>
<div class="report-heading">
    <h1>Leave Management</h1>
    <div class="report-actions"><a class="button" href="/leave/apply">Apply for leave</a><a class="button button-secondary" href="/leave/review">Review queue</a></div>
</div>
<form class="hr-filters" method="get" action="/leave">
    <div class="form-field"><label for="balance-year">Entitlement year</label><input id="balance-year" name="year" type="number" min="1900" max="9999" value="<?= (int)$data['year'] ?>"></div>
    <button class="button button-secondary">Show balances</button>
</form>
<?php if ($data['positionTerms']): $terms = $data['positionTerms']; ?>
    <p><?= e($terms['name'] ?? 'Verified grade') ?> · <?= e(\Dtrms\Services\EmployeeLeaveCalendar::GRADES[$terms['grade']]) ?>
        · Annual allowance <?= e(ngn_amount($terms['allowance_amount'])) ?></p>
<?php endif; ?>
<?php require $directory . '/employee-leave/balances.php'; ?>
<?php $totals = array_column($data['counts'],'total','stage'); ?>
<div class="card-grid">
    <?php foreach (['Pending'=>array_sum(array_intersect_key($totals,array_flip(['supervisor','hod','hr','control','final']))),
        'Approved'=>$totals['processed'] ?? 0,'Rejected'=>$totals['rejected'] ?? 0,'Returned'=>$totals['returned'] ?? 0] as $label=>$count): ?>
        <div class="card hr-metric"><h2><?= e($label) ?></h2><strong><?= (int)$count ?></strong></div>
    <?php endforeach; ?>
</div>
<section class="card staff-panel">
    <h2>My applications</h2>
    <?php if (!$data['requests']): ?><p>No leave applications on this page.</p><?php endif; ?>
    <div class="table-scroll" tabindex="0"><table class="hr-table">
        <thead><tr><th>Application</th><th>Leave type</th><th>Dates</th><th>Working days</th><th>Status</th><th>Annual allowance</th></tr></thead>
        <tbody><?php foreach ($data['requests'] as $row): ?>
            <tr><th scope="row"><a href="/leave/view?id=<?= (int)$row['id'] ?>">#<?= (int)$row['id'] ?></a></th>
                <td><?= e($row['type_label'] ?? $data['policies'][$row['type_code']]['label']) ?></td>
                <td><?= e($row['start_date'] . ' â€“ ' . $row['end_date']) ?></td><td><?= (int)$row['working_days'] ?></td>
                <td><?= e(EmployeeLeave::STAGES[$row['stage']]) ?></td>
                <td><?= e(match($row['register_status']) {'paid'=>'Paid','outstanding'=>'Not yet paid','covered'=>'Tracked on another application',default=>'â€”'}) ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <nav class="hr-pagination report-actions" aria-label="Leave history pages">
        <?php if ($data['page']>1): ?><a href="/leave?<?= e(http_build_query(['year'=>$data['year'],'page'=>$data['page']-1])) ?>">Previous page</a><?php endif; ?>
        <?php if (count($data['requests'])===25): ?><a href="/leave?<?= e(http_build_query(['year'=>$data['year'],'page'=>$data['page']+1])) ?>">Next page</a><?php endif; ?>
    </nav>
</section>
<?php if ($data['yearRecord']): ?>
<section class="card staff-panel">
    <h2>Calendar-year transactions</h2>
    <p><?= $data['yearRecord']['finalized_at'] ? 'Opening' : 'Projected opening' ?> entitlements for <?= (int)$data['year'] ?>. Annual <?= $data['yearRecord']['opening_annual'] ?? 'â€”' ?> days Â· Casual <?= $data['yearRecord']['opening_casual'] ?? 'â€”' ?> days.</p>
    <?php if (!$data['transactions']): ?><p>No recorded transactions for this year.</p><?php endif; ?>
    <div class="table-scroll" tabindex="0"><table class="hr-table">
        <thead><tr><th>Application</th><th>Action</th><th>Date</th><th>Reserved change</th><th>Approved change</th></tr></thead>
        <tbody><?php foreach ($data['transactions'] as $transaction): ?><tr>
            <th scope="row"><a href="/leave/view?id=<?= (int)$transaction['request_id'] ?>">#<?= (int)$transaction['request_id'] ?></a></th>
            <td><?= e(ucfirst($transaction['action'])) ?></td><td><?= e(report_timestamp($transaction['acted_at'])) ?></td>
            <td><?= (int)$transaction['reserved_delta'] ?></td><td><?= (int)$transaction['approved_delta'] ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
</section>
<?php endif; ?>
<?php if ($data['legacy']): ?>
<section class="card staff-panel"><h2>Earlier HR-registered leave</h2>
    <div class="table-scroll" tabindex="0"><table class="hr-table"><thead><tr><th>Leave type</th><th>Dates</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($data['legacy'] as $row): ?><tr>
            <th scope="row"><?= e($data['policies'][$row['leave_type']]['label']) ?></th>
            <td><?= e($row['start_date'] . ' â€“ ' . $row['end_date']) ?></td><td><?= e(ucfirst($row['status'])) ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
</section>
<?php endif; ?>
