<?php if (!$sectionRows): ?><p>No applications match this section and the selected filters.</p><?php else: ?>
<div class="table-scroll" tabindex="0"><table class="hr-table">
    <thead><tr><th>Employee</th><th>Staff ID</th><th>Department</th><th>Position</th><th>Leave type</th>
        <th>Start date</th><th>End date</th><th>Working days</th><th>Entered review</th><th>Current status</th><th>Action</th></tr></thead>
    <tbody><?php foreach ($sectionRows as $row): ?><tr>
        <th scope="row"><?= e($row['employee_name']) ?></th><td><?= e($row['staff_id'] ?? 'Unavailable') ?></td>
        <td><?= e($row['department']) ?></td><td><?= e($row['employee_position'] ?? 'Unavailable') ?></td>
        <td><?= e($row['label']) ?></td><td><?= e($row['start_date']) ?></td><td><?= e($row['end_date']) ?></td>
        <td><?= (int)$row['working_days'] ?></td><td><?= e(report_timestamp($row['entered_control'])) ?></td>
        <td><?= e(\Dtrms\Services\EmployeeLeave::STAGES[$row['stage']]) ?></td>
        <td><a href="/leave/view?id=<?= (int)$row['id'] ?>"><?= $row['stage']==='control'?'Review application':'View application' ?></a></td>
    </tr><?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>
