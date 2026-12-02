<?php foreach ($data['pendingActions'] as $panel): ?>
<section class="card staff-panel control-pending" aria-label="<?= e($panel['title']) ?>">
    <h2><?= e($panel['title']) ?></h2>
    <?php if (!$panel['total']): ?>
        <p>You're all caught up. No pending actions.</p>
    <?php else: ?>
        <p><strong><?= (int)$panel['total'] ?> pending <?= $panel['total']===1?'action':'actions' ?></strong>
            <?php if ($panel['total']>count($panel['rows'])): ?>
                <span>Showing the <?= count($panel['rows']) ?> most recently received.</span>
            <?php endif; ?>
        </p>
        <div class="table-scroll" tabindex="0"><table class="hr-table">
            <thead><tr><th>Employee</th><th>Staff ID</th><th>Department</th><th>Position</th><th>Type</th>
                <th>Relevant dates</th><th>Received</th><th>Stage</th><th>Action</th></tr></thead>
            <tbody><?php foreach ($panel['rows'] as $task): ?><tr>
                <th scope="row"><?= e($task['name']) ?></th><td><?= e($task['staff_id'] ?? 'Unavailable') ?></td>
                <td><?= e($task['department'] ?? 'Unavailable') ?></td><td><?= e($task['display_position'] ?? 'Unavailable') ?></td>
                <td><?= e($task['kind']) ?></td><td><?= e($task['start_date'] . ($task['end_date']===$task['start_date']?'':' to ' . $task['end_date'])) ?></td>
                <td><?= e(report_timestamp($task['received_at'])) ?></td><td><?= e($task['stage']) ?></td>
                <td><a href="<?= e($task['path'] . (int)$task['id']) ?>"><?= e($task['action']) ?></a></td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
</section>
<?php endforeach; ?>
