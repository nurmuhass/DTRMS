<?php if ($data['error']): ?><p class="alert" role="alert"><?= e($data['error']) ?></p><?php endif; ?>
<div class="report-heading"><h1>Leave policies</h1><a href="/hr-manager/positions">Position and Leave Policy Management</a></div>
<p>Leave year runs from January 1 to December 31. <a href="/hr-manager/submissions/holidays">Manage public holidays</a>.</p>
<p class="intro">Blank entitlement fields mean the category has no entitlement. Managed positions carry their own annual leave days. Casual leave and other rules follow the effective policy.</p>
<form method="get" action="/leave/policies" class="hr-filters">
    <div class="form-field"><label for="policy-date">Show policies effective on</label><input id="policy-date" type="date" name="as_of" value="<?= e($data['asOf']) ?>" required></div>
    <button class="button button-secondary">Show policies</button>
</form>
<?php foreach ($data['policies'] as $code=>$policy): ?>
<section class="card staff-panel">
    <h2><?= e($policy['label']) ?></h2>
    <p><?= $policy['effective_from']==='1000-01-01'?'Initial policy':'Effective from ' . e($policy['effective_from']) ?></p>
    <form action="/leave/policies" method="post">
        <?php require $directory . '/auth/csrf.php'; ?>
        <input type="hidden" name="code" value="<?= e($code) ?>">
        <div class="form-field"><label for="<?= e($code . '-label') ?>">Leave type name</label>
            <input id="<?= e($code . '-label') ?>" name="label" maxlength="80" value="<?= e($policy['label']) ?>" required>
        </div>
        <div class="form-field"><label for="<?= e($code . '-effective') ?>">Effective date</label>
            <input type="date" id="<?= e($code . '-effective') ?>" name="effective_from" min="<?= e(date('Y-m-d')) ?>" value="<?= e(date('Y-m-d')) ?>" required>
        </div>
        <div class="hr-filters">
            <?php foreach (['senior_days'=>'Management / Senior days','intermediate_days'=>'Intermediate days','junior_days'=>'Junior days',
                'max_workdays'=>'Maximum working days','max_months'=>'Maximum calendar months',
                'max_past_days'=>'Maximum days before today','max_future_days'=>'Maximum days after today'] as $key=>$label): ?>
                <div class="form-field"><label for="<?= e($code . '-' . $key) ?>"><?= e($label) ?></label>
                    <input id="<?= e($code . '-' . $key) ?>" type="number" name="<?= e($key) ?>" min="<?= in_array($key,['max_workdays','max_months'],true)?1:0 ?>"
                        max="<?= $key==='max_months'?24:730 ?>" value="<?= e((string)($policy[$key] ?? '')) ?>"></div>
            <?php endforeach; ?>
        </div>
        <?php if ($code==='annual'): ?>
            <fieldset><legend>Annual calendar-year rules</legend><div class="hr-filters">
                <div class="form-field"><label for="annual-carry">Maximum unused days to carry into this year</label>
                    <input id="annual-carry" type="number" name="carry_forward_days" min="0" max="366" value="<?= (int)($policy['carry_forward_days'] ?? 0) ?>"></div>
                <div class="form-field"><label for="annual-overdraw">Authorized days above entitlement</label>
                    <input id="annual-overdraw" type="number" name="overdraw_days" min="0" max="366" value="<?= (int)($policy['overdraw_days'] ?? 0) ?>"></div>
                <label><input type="checkbox" name="prorate" value="1"<?= !empty($policy['prorate'])?' checked':'' ?>> Prorate for hires and position changes</label>
            </div></fieldset>
        <?php endif; ?>
        <fieldset><legend>Eligible employee categories</legend>
            <div class="report-actions">
                <?php foreach (\Dtrms\Services\EmployeeLeaveCalendar::GRADES as $grade=>$label): ?>
                    <label><input type="checkbox" name="eligible_grades[]" value="<?= e($grade) ?>"
                        <?= in_array($grade,explode(',',$policy['eligible_grades']),true)?'checked':'' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <div class="report-actions">
            <?php foreach (['consumes_balance'=>'Deduct from entitlement','document_required'=>'Supporting document required',
                'allowance'=>'Track annual leave allowance'] as $key=>$label): ?>
                <?php if ($key!=='allowance' || $code==='annual'): ?><label><input type="checkbox" name="<?= e($key) ?>" value="1"<?= $policy[$key]?' checked':'' ?>> <?= e($label) ?></label><?php endif; ?>
            <?php endforeach; ?>
        </div>
        <p><?= $code==='annual'?'Annual leave requires Internal Control review before HR final processing.':'HR approval completes this leave type.' ?></p>
        <div class="report-actions"><button class="button">Save <?= e($policy['label']) ?> policy</button></div>
    </form>
</section>
<?php endforeach; ?>

<?php if ($data['versions']): ?>
<section class="card staff-panel"><h2>Leave policy history</h2>
    <div class="table-scroll"><table class="hr-table">
        <thead><tr><th>Leave policy</th><th>Effective date</th><th>Changed by</th></tr></thead>
        <tbody><?php foreach ($data['versions'] as $term): ?><tr><th scope="row"><?= e($term['label']) ?></th>
            <td><a href="/leave/policies?as_of=<?= e($term['effective_from']) ?>"><?= e($term['effective_from']) ?></a></td><td><?= e($term['changer']) ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
</section>
<?php endif; ?>
