<?php use Dtrms\Services\EmployeeLeave; $maySeeAllowance=$data['hr'] || \Dtrms\Middleware\Access::permits($data['principal'],EmployeeLeave::PAYMENT); ?>
<div class="report-heading"><h1><?= e($data['title']) ?></h1><div class="report-actions">
    <?php if (!EmployeeLeave::office($data['principal'])): ?><a href="/leave">My leave</a><?php endif; ?>
    <?php if ($data['canSeeBalances']): ?><a href="/leave/balances">Employee leave balances</a><?php endif; ?>
    <?php if ($maySeeAllowance || $data['control']): ?><a href="/leave/allowances"><?= $data['control']?'Annual Leave Allowance Payment Register':'Annual Leave Allowances Awaiting Payment' ?></a><?php endif; ?>
    <?php if (\Dtrms\Middleware\Access::permits($data['principal'],'hr_manage_organization','hr_manager')): ?>
        <a href="/leave/policies">Leave policies</a><a href="/hr-manager/leaves">HR-registered leave</a>
    <?php endif; ?>
</div></div>
<?php if ($data['control']): ?>
<section class="card staff-panel control-pending" aria-labelledby="control-review-heading">
    <h2 id="control-review-heading">Pending Internal Control Review</h2>
    <p><strong><?= (int)$data['pendingControl'] ?> annual leave applications awaiting review</strong></p>
    <div class="report-actions">
        <?php if ($data['activity']): ?><a href="/leave/review">Internal Control review queue</a>
        <?php else: ?><a href="/leave/review?control_activity=all">All leave activity</a><?php endif; ?>
    </div>
    <?php if (!$data['activity']): ?>
        <?php $sectionRows = $data['controlSections']['Pending Internal Control Review']['rows']; ?>
        <?php require $directory . '/employee-leave/control-rows.php'; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php $counts = array_column($data['counts'],'total','stage'); ?>
<div class="staff-stats">
    <?php foreach (['Total requests'=>array_sum($counts)] + array_combine(array_values(EmployeeLeave::STAGES),
        array_map(static fn ($stage): int => (int)($counts[$stage] ?? 0),array_keys(EmployeeLeave::STAGES))) as $label=>$total): ?>
        <?php if ($data['canSeeBalances'] || $total): ?><div class="card staff-stat"><span><?= e($label) ?></span><strong><?= (int)$total ?></strong></div><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($data['hr']): ?>
        <div class="card staff-stat"><span>Employees currently on leave</span><strong><?= (int)$data['onLeave'] ?></strong></div>
        <div class="card staff-stat"><span>Outstanding annual allowances</span><strong><?= (int)$data['outstanding'] ?></strong></div>
    <?php endif; ?>
</div>
<section class="card staff-panel">
    <h2>Find requests</h2>
    <form class="hr-filters" action="/leave/review" method="get">
        <?php if ($data['activity']): ?><input type="hidden" name="control_activity" value="all"><?php endif; ?>
        <div class="form-field"><label for="leave-filter-q">Employee name or staff ID</label><input id="leave-filter-q" name="q" maxlength="150" value="<?= e($data['filters']['q']) ?>"></div>
        <div class="form-field"><label for="leave-filter-dept">Department</label><select id="leave-filter-dept" name="department"><option value="">All</option>
                <?php foreach ($data['departments'] as $department): ?><option value="<?= (int)$department['id'] ?>"<?= $data['filters']['department']===(int)$department['id']?' selected':'' ?>><?= e($department['name']) ?></option><?php endforeach; ?>
            </select></div>
        <?php if ($data['canSeeBalances']): ?>
            <div class="form-field"><label for="leave-filter-person">Employee</label><select id="leave-filter-person" name="employee"><option value="">All</option>
                <?php foreach ($data['employees'] as $employee): ?><option value="<?= (int)$employee['id'] ?>"<?= $data['filters']['employee']===(int)$employee['id']?' selected':'' ?>><?= e($employee['name'] . ($employee['staff_id']?' Â· ' . $employee['staff_id']:'')) ?></option><?php endforeach; ?>
            </select></div>
            <div class="form-field"><label for="leave-filter-position">Position</label><input id="leave-filter-position" name="position" maxlength="120" value="<?= e($data['filters']['position']) ?>"></div>
        <?php endif; ?>
        <?php foreach (array_filter(['type'=>['Leave type',array_map(static fn (array $policy): string => $policy['label'],$data['policies'])], 'stage'=>['Current stage',EmployeeLeave::STAGES],
            'status'=>['Approval status',['pending'=>'Pending','approved'=>'Approved','returned'=>'Returned','rejected'=>'Rejected','cancelled'=>'Cancelled']],
            'payment'=>$maySeeAllowance ? ['Payment status',['outstanding'=>'Not yet paid','paid'=>'Paid']] : null]) as $key=>[$label,$options]): ?>
            <div class="form-field"><label for="leave-filter-<?= e($key) ?>"><?= e($label) ?></label><select id="leave-filter-<?= e($key) ?>" name="<?= e($key) ?>"><option value="">All</option>
                <?php foreach ($options as $option=>$text): ?><option value="<?= e($option) ?>"<?= $option===$data['filters'][$key]?' selected':'' ?>><?= e($text) ?></option><?php endforeach; ?>
            </select></div>
        <?php endforeach; ?>
        <div class="form-field"><label for="leave-filter-year">Calendar leave year</label>
            <input id="leave-filter-year" name="year" type="number" min="1900" max="9999" value="<?= $data['filters']['year'] ?: '' ?>"></div>
        <?php foreach (['from'=>'From date','until'=>'Through date'] as $key=>$label): ?>
            <div class="form-field"><label for="leave-filter-<?= e($key) ?>"><?= e($label) ?></label><input id="leave-filter-<?= e($key) ?>" type="date" name="<?= e($key) ?>" value="<?= e($data['filters'][$key]) ?>"></div>
        <?php endforeach; ?>
        <button class="button">Apply filters</button>
    </form>
    <?php if ($data['hr']): ?>
        <div class="report-actions">
            <a href="/leave/review?<?= e(http_build_query(['format'=>'pdf']+$data['filters'])) ?>">Export PDF</a>
            <a href="/leave/review?<?= e(http_build_query(['format'=>'xlsx']+$data['filters'])) ?>">Export Excel</a>
        </div>
    <?php endif; ?>
</section>
<?php if ($data['balances']): ?><h2><?= e($data['employee']['name']) ?></h2><?php require $directory . '/employee-leave/balances.php'; ?><?php endif; ?>
<?php if ($data['controlSections']): ?>
    <?php foreach (array_slice($data['controlSections'],1) as $label=>$section): ?>
        <section class="card staff-panel">
            <h2><?= e($label) ?></h2>
            <p><?= (int)$section['count'] ?> matching applications</p>
            <?php $sectionRows = $section['rows']; require $directory . '/employee-leave/control-rows.php'; ?>
        </section>
    <?php endforeach; ?>
    <div class="report-actions">
        <?php if ($data['page']>1): ?><a href="/leave/review?<?= e(http_build_query(['page'=>$data['page']-1]+($data['activity']?['control_activity'=>'all']:[])+$data['filters'])) ?>">Previous page</a><?php endif; ?>
        <?php if (in_array(true,array_column($data['controlSections'],'next'),true)): ?><a href="/leave/review?<?= e(http_build_query(['page'=>$data['page']+1]+($data['activity']?['control_activity'=>'all']:[])+$data['filters'])) ?>">Next page</a><?php endif; ?>
    </div>
<?php else: ?>
<section class="card staff-panel">
    <h2>Leave applications</h2>
    <?php if (!$data['requests']): ?><p>No requests match these filters.</p><?php endif; ?>
    <div class="table-scroll" tabindex="0"><table class="hr-table">
        <thead><tr><th>Employee</th><th>Department</th><th>Leave type</th><th>Dates</th><th>Working days</th><th>Current stage</th><?php if ($maySeeAllowance): ?><th>Annual leave allowance</th><th>Payment status</th><?php endif; ?></tr></thead>
        <tbody><?php foreach ($data['requests'] as $row): ?><tr>
            <th scope="row"><a href="/leave/view?id=<?= (int)$row['id'] ?>"><?= e($row['employee_name']) ?> Â· #<?= (int)$row['id'] ?></a>
                <?php if ($row['staff_id']): ?><small><?= e($row['staff_id']) ?></small><?php endif; ?>
                <?php if ($row['employee_position']): ?><small><?= e($row['employee_position']) ?></small><?php endif; ?></th>
            <td><?= e($row['department']) ?></td><td><?= e($row['label']) ?></td><td><?= e($row['start_date'] . ' â€“ ' . $row['end_date']) ?></td>
            <td><?= (int)$row['working_days'] ?></td><td><?= e(EmployeeLeave::STAGES[$row['stage']]) ?></td>
            <?php if ($maySeeAllowance): ?>
                <td><?= e($row['allowance_amount']===null?'â€”':ngn_amount($row['allowance_amount'])) ?></td>
                <td><?= e(match($row['payment_status']) {'paid'=>'Paid','outstanding'=>'Not yet paid',
                    'covered'=>'Tracked on another application',default=>'—'}) ?></td>
            <?php endif; ?>
        </tr><?php endforeach; ?></tbody>
    </table></div>
    <nav class="hr-pagination report-actions" aria-label="Leave queue pages">
        <?php if ($data['page']>1): ?><a href="/leave/review?<?= e(http_build_query(['page'=>$data['page']-1]+($data['activity']?['control_activity'=>'all']:[])+$data['filters'])) ?>">Previous page</a><?php endif; ?>
        <?php if (count($data['requests'])===25): ?><a href="/leave/review?<?= e(http_build_query(['page'=>$data['page']+1]+($data['activity']?['control_activity'=>'all']:[])+$data['filters'])) ?>">Next page</a><?php endif; ?>
    </nav>
</section>

<?php endif; ?>
