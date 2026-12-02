<?php use Dtrms\Services\EmployeeLeaveCalendar; ?>
<div class="report-heading">
    <h1>Position and Leave Policy Management</h1>
    <div class="report-actions"><a class="button" href="/hr-manager/positions/edit">Create position</a><a class="button button-secondary" href="/leave/policies">Leave policy rules</a><a class="button button-secondary" href="/hr-manager/submissions/holidays">Public holidays</a></div>
</div>
<form class="hr-filters" method="get" action="/hr-manager/positions">
    <div class="form-field"><label for="position-as-of">Effective on</label><input id="position-as-of" name="as_of" type="date" value="<?= e($data['date']) ?>" required></div>
    <div class="form-field"><label for="position-filter">Staff grouped by position</label><select id="position-filter" name="position"><option value="">All positions</option>
        <?php foreach ($data['positions'] as $position): ?><option value="<?= (int)$position['id'] ?>"<?= $data['position']===(int)$position['id']?' selected':'' ?>><?= e($position['name']) ?></option><?php endforeach; ?>
    </select></div>
    <div class="form-field"><label for="classification-search">Employee name or ID</label><input id="classification-search" name="q" value="<?= e($data['search']) ?>"></div>
    <div class="form-field"><label for="classification-department">Department</label><select id="classification-department" name="department"><option value="">All departments</option>
        <?php foreach ($data['departments'] as $department): ?><option value="<?= (int)$department['id'] ?>"<?= $data['department']===(int)$department['id']?' selected':'' ?>><?= e($department['name']) ?></option><?php endforeach; ?>
    </select></div>
    <div class="form-field"><label for="classification-filter">Classification review</label><select id="classification-filter" name="classification"><option value="">All employees</option>
        <?php foreach (['verified'=>'Verified','pending'=>'Pending HR Classification','position'=>'No managed position','title'=>'Missing job title','conflict'=>'Inactive or conflicting position','allowance'=>'Allowance reconciliation'] as $code=>$label): ?>
            <option value="<?= e($code) ?>"<?= $data['status']===$code?' selected':'' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
    </select></div>
    <button class="button">Show positions</button>
</form>
<section class="card staff-panel">
    <h2>Position catalog</h2>
    <div class="table-scroll" tabindex="0"><table class="hr-table">
        <thead><tr><th>Position</th><th>Category</th><th>Annual leave days</th><th>Annual leave allowance</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($data['positions'] as $position): ?>
            <tr><th scope="row"><a href="/hr-manager/positions/edit?id=<?= (int)$position['id'] ?>"><?= e($position['name']) ?></a></th>
                <td><?= e(EmployeeLeaveCalendar::GRADES[$position['grade']]) ?></td><td><?= (int)$position['annual_days'] ?></td>
                <td><?= e(ngn_amount($position['allowance_amount'])) ?></td><td><?= $position['is_active']?'Active':'Inactive' ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
</section>
<section class="card staff-panel">
    <h2>Employee classification review</h2>
    <div class="table-scroll" tabindex="0"><table class="hr-table">
        <thead><tr><th>Position</th><th>Employee</th><th>Staff ID</th><th>Department</th></tr></thead>
        <tbody><?php $group = false; foreach ($data['staff'] as $member): ?>
            <?php if ($group!==$member['position_id']): $group=$member['position_id']; ?>
                <tr class="position-group"><th colspan="4" scope="colgroup"><?= e($member['position_name'] ?? 'No managed position assigned') ?></th></tr>
            <?php endif; ?>
            <tr><td><?= e($member['position_name'] ?? 'Unassigned') ?>
                <div><?= $member['verified']?'Verified classification':'Pending HR Classification' ?></div>
                <?php if ($member['missing_title']): ?><div>Missing job title</div><?php endif; ?>
                <?php if ($member['conflict']): ?><div>Inactive or conflicting position terms</div><?php endif; ?>
                <?php if ($member['unresolved']): ?><div>Historical allowance requires reconciliation</div><?php endif; ?>
            </td>
                <th scope="row"><a href="/hr-manager/positions/assign?id=<?= (int)$member['id'] ?>"><?= e($member['name']) ?></a></th>
                <td><?= e($member['staff_id'] ?? 'â€”') ?></td><td><?= e($member['department'] ?? 'Unassigned') ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php if (!$data['staff']): ?><p>No staff match this position and date.</p><?php endif; ?>
    <?php $pageLink = static fn (int $page): string => '/hr-manager/positions?' . http_build_query(['as_of'=>$data['date'],'position'=>$data['position'],'q'=>$data['search'],'department'=>$data['department'],'classification'=>$data['status'],'page'=>$page]); ?>
    <div class="report-actions hr-pagination">
        <?php if ($data['page']>1): ?><a href="<?= e($pageLink($data['page']-1)) ?>">Previous page</a><?php endif; ?>
        <?php if ($data['next']): ?><a href="<?= e($pageLink($data['page']+1)) ?>">Next page</a><?php endif; ?>
    </div>
</section>
