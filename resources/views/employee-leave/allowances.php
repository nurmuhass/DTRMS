<?php
$filters = $data['filters'];
$labels = ['unpaid'=>'Unpaid','paid'=>'Paid','ineligible'=>'Not eligible'];
?>
<div class="report-heading"><div><h1><?= e($data['title']) ?></h1>
<?php if ($data['canPay'] && $filters['status']==='unpaid'): ?><h2>Annual Leave Allowances Awaiting Payment</h2><?php endif; ?>
</div><a href="/leave/review">Leave review</a></div>
<section class="card staff-panel">
<form method="get" action="/leave/allowances" class="report-actions">
    <div class="form-field"><label for="allowance-year">Leave year</label><input id="allowance-year" name="year" type="number" min="1900" max="9999" value="<?= $filters['year'] ?>"></div>
    <div class="form-field"><label for="allowance-department">Department</label><select id="allowance-department" name="department">
        <option value="">All departments</option><?php foreach ($data['departments'] as $option): ?>
        <option value="<?= (int)$option['id'] ?>" <?= (int)$option['id']===$filters['department']?'selected':'' ?>><?= e($option['name']) ?></option><?php endforeach; ?>
    </select></div>
    <div class="form-field"><label for="allowance-employee">Employee</label><select id="allowance-employee" name="employee">
        <option value="">All employees</option><?php foreach ($data['employees'] as $option): ?>
        <option value="<?= (int)$option['id'] ?>" <?= (int)$option['id']===$filters['employee']?'selected':'' ?>><?= e($option['name'] . ' (' . $option['staff_id'] . ')') ?></option><?php endforeach; ?>
    </select></div>
    <div class="form-field"><label for="allowance-location">Location (HQ/State)</label><input id="allowance-location" name="location" value="<?= e($filters['location']) ?>"></div>
    <div class="form-field"><label for="allowance-status">Payment status</label><select id="allowance-status" name="status">
        <option value="">All statuses</option><?php foreach ($labels+['combined'=>'Paid and unpaid'] as $value=>$label): ?>
        <option value="<?= e($value) ?>" <?= $value===$filters['status']?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?>
    </select></div>
    <button class="button">Apply filters</button>
</form>
<div class="report-actions">
<?php foreach (['unpaid'=>'Unpaid employees','paid'=>'Paid employees','ineligible'=>'Not yet eligible','combined'=>'Combined register'] as $status=>$label): ?>
<a href="/leave/allowances?<?= e(http_build_query(['status'=>$status]+$filters)) ?>"><?= e($label) ?></a>
<?php endforeach; ?>
<?php foreach (['pdf'=>'PDF','xlsx'=>'Excel','csv'=>'CSV'] as $format=>$label): ?>
<a href="/leave/allowances?<?= e(http_build_query(['format'=>$format]+$filters)) ?>">Download <?= e($label) ?></a>
<?php endforeach; ?>
</div>
<dl><?php foreach ($data['totals'] as $label=>$total): ?>
<dt><?= e($label) ?></dt><dd><?= e(is_int($total) ? (string)$total : ngn_amount($total)) ?></dd>
<?php endforeach; ?></dl>
<div class="table-scroll" tabindex="0"><table class="hr-table">
<thead><tr><?php foreach (['Staff ID','Employee','Department','Position','Location','Year','Applications','Days','Allowance','Status','Completed','Payment details','Action'] as $label): ?><th scope="col"><?= e($label) ?></th><?php endforeach; ?></tr></thead>
<tbody>
<?php if (!$data['rows']): ?><tr><td colspan="13">No employees match these filters.</td></tr><?php endif; ?>
<?php foreach ($data['rows'] as $row): ?><tr>
    <?php foreach (['staff_id','name','department','position','location','year','count','days'] as $key): ?><td><?= e((string)$row[$key]) ?></td><?php endforeach; ?>
    <td><?= $row['amount']===null ? '—' : e(ngn_amount($row['amount'])) ?></td>
    <td><?= e($labels[$row['status']]) ?><?php if ($row['reason']): ?><br><?= e($row['reason']) ?><?php endif; ?></td>
    <td><?= e((string)$row['completed']) ?></td>
    <td><?php foreach (['payment_date'=>'Date','reference'=>'Reference','remarks'=>'Remarks','recorder'=>'Processed by'] as $key=>$label): ?>
        <?php if ($row[$key]!==null && $row[$key]!==''): ?><div><?= e($label . ' ' . $row[$key]) ?></div><?php endif; ?>
    <?php endforeach; ?></td>
    <td><?php if ($data['canPay'] && $row['status']==='unpaid'): ?><a href="/leave/view?id=<?= $row['id'] ?>">Record payment</a><?php endif; ?>
    <details><summary>Supporting applications</summary><ul><?php foreach ($row['applications'] as $id): ?><li><a href="/leave/view?id=<?= (int)$id ?>">Application #<?= (int)$id ?></a></li><?php endforeach; ?></ul></details></td>
</tr><?php endforeach; ?>
</tbody></table></div>
</section>
