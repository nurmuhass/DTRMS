<?php $summary = $data['balanceSummary']; $balance = $summary['balance']; ?>
<section class="card staff-panel">
    <h2>Annual leave balance for <?= (int)$summary['year'] ?></h2>
    <form class="hr-filters" action="/leave/view" method="get">
        <input type="hidden" name="id" value="<?= (int)$data['request']['id'] ?>">
        <label for="annual-balance-year">Leave year</label>
        <select id="annual-balance-year" name="year">
        <?php for ($year=(int)substr($data['request']['start_date'],0,4);$year<=(int)substr($data['request']['end_date'],0,4);$year++): ?>
            <option value="<?= $year ?>"<?= $year===$summary['year']?' selected':'' ?>><?= $year ?></option>
        <?php endfor; ?>
        </select>
        <button class="button button-secondary">Show balance</button>
    </form>
    <div class="table-scroll" tabindex="0"><table class="hr-table">
        <thead><tr><th>Annual entitlement</th><th>Approved days</th><th>Pending reserved days</th><th>Remaining available days</th></tr></thead>
        <tbody><tr>
            <td><?= $balance['entitlement']===null?'Pending HR Classification':(int)$balance['entitlement'] ?></td>
            <td><?= (int)$balance['taken'] ?></td><td><?= (int)$balance['pending'] ?></td>
            <td><?= $balance['remaining']===null?'Pending HR Classification':(int)$balance['remaining'] ?></td>
        </tr></tbody>
    </table></div>
    <h3>Applications contributing to this balance</h3>
    <?php if (!$summary['requests'] && !$summary['legacy']): ?><p>No approved or reserved annual days are recorded for this year.</p><?php endif; ?>
    <ul>
    <?php foreach ($summary['requests'] as $item): ?>
        <li><a href="/leave/view?id=<?= (int)$item['id'] ?>">Application #<?= (int)$item['id'] ?></a>
            <?= e($item['start_date'] . ' to ' . $item['end_date']) ?>,
            <?= (int)$item['workdays'] ?> <?= $item['stage']==='processed'?'approved':'reserved' ?> days in this year</li>
    <?php endforeach; ?>
    <?php foreach ($summary['legacy'] as $item): ?>
        <li>Approved HR-registered leave, <?= e($item['start_date'] . ' to ' . $item['end_date']) ?>.
            Overlapping working days count once.</li>
    <?php endforeach; ?>
    </ul>
</section>
