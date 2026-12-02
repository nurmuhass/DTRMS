<section class="card staff-panel">
    <h2>Leave balances for <?= (int)$data['year'] ?></h2>
    <div class="table-scroll" tabindex="0">
        <table class="hr-table">
            <thead><tr><th>Leave type</th><th>Annual entitlement</th><th>Approved days</th><th>Pending reserved days</th><th>Remaining available days</th></tr></thead>
            <tbody>
            <?php foreach ($data['balances'] as $label=>$balance): ?>
                <tr><th scope="row"><?= e($label) ?></th>
                    <?php foreach (['entitlement','taken','pending','remaining'] as $key): ?>
                        <td><?= ($key==='entitlement' && !empty($balance['classification_pending'])) ? 'Pending HR Classification' : ($balance[$key]===null ? '—' : (int)$balance[$key]) ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
