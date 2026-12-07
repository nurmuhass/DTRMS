<?php
use Dtrms\Middleware\Access;
use Dtrms\Services\EmployeeLeave;
$request = $data['request'];
$history = $data['history'];
$stage = $request['stage'];
$latest = [];
foreach ($history as $event) {
    if ($event['action']==='restarted') {
        $latest = [];
    }
    $latest[$event['stage']] = $event;
}
$control = Access::permits($data['principal'],EmployeeLeave::CONTROL);
$maySeeAllowance = $data['own'] || $control || Access::permits($data['principal'],EmployeeLeave::HR) || Access::permits($data['principal'],EmployeeLeave::PAYMENT);
$actionPath = '/leave/view?id=' . (int)$request['id'];
?>
<?php if ($data['error']): ?><p class="alert" role="alert"><?= e($data['error']) ?></p><?php endif; ?>
<div class="report-heading"><div><h1><?= e($data['title']) ?></h1><p class="intro"><?= e(EmployeeLeave::STAGES[$stage]) ?></p></div>
    <div class="report-actions"><?php if (!EmployeeLeave::office($data['principal'])): ?><a href="/leave">My leave</a><?php endif; ?><a href="/leave/review">Review queue</a>
    <?php if ($data['own'] && $stage==='returned'): ?><a class="button" href="/leave/apply?id=<?= (int)$request['id'] ?>">Correct and resubmit</a><?php endif; ?></div>
</div>
<section class="card staff-panel">
    <h2>Application details</h2>
    <dl class="report-facts">
        <?php foreach (['Employee'=>$request['employee_name'],'Staff ID'=>$request['staff_id'],'Position'=>$request['employee_position'],'Department'=>$request['department'],
            'Direct supervisor'=>$request['supervisor_name'],'Primary supervisor'=>$request['primary_supervisor'],'Backup supervisor'=>$request['backup_supervisors'],'Application time'=>report_timestamp($request['created_at']),'Leave type'=>$request['label'],
            'Start date'=>$request['start_date'],'End date'=>$request['end_date'],'Requested working days'=>(string)$request['working_days'],
            'Calendar days'=>(string)((new DateTimeImmutable($request['start_date']))->diff(new DateTimeImmutable($request['end_date']))->days+1),
            'Location'=>$request['location'],'Contact'=>$request['contact']] as $label=>$fact): ?>
            <div><dt><?= e($label) ?></dt><dd><?= e($fact ?? 'Unassigned') ?></dd></div>
        <?php endforeach; ?>
    </dl>
    <?php if ($request['reason']!==''): ?><h3>Reason</h3><p class="report-text"><?= e($request['reason']) ?></p><?php endif; ?>
    <?php if ($request['additional']): ?><h3>Additional information</h3><p class="report-text"><?= e($request['additional']) ?></p><?php endif; ?>
    <?php if ($request['attachment_path'] && $data['mayDownload']): ?><p><a href="/leave/document?id=<?= (int)$request['id'] ?>">Download supporting document</a></p><?php endif; ?>
</section>
<?php if ($data['reportConflicts']): ?>
<section class="card staff-panel"><h2>Reports on approved leave dates</h2><ul>
    <?php foreach ($data['reportConflicts'] as $conflict): ?><li><?= e($conflict['report_date'] . ' Â· ' . ($conflict['reference_number'] ?? 'Daily report')) ?></li><?php endforeach; ?>
</ul></section>
<?php endif; ?>
<section class="card staff-panel">
    <h2>Approval progress</h2>
    <ol class="leave-timeline">
        <?php foreach (['submission'=>'Employee submission'] + array_intersect_key(EmployeeLeave::STAGES,array_flip($data['stages'])) as $key=>$label): ?>
            <?php $event = $latest[$key] ?? null;
            $progress = match (true) {
                $key===$stage => 'Current',
                $event===null => 'Pending',
                $event['action']==='return' => 'Returned',
                $event['action']==='reject' => 'Rejected',
                $event['action']==='approve' || $key==='submission' => 'Completed',
                default => ucfirst($event['action']),
            }; ?>
            <li data-progress="<?= e(strtolower($progress)) ?>"><strong><?= e($label) ?></strong><span><?= e($progress) ?></span>
                <?php if ($event): ?><small><?= e($event['actor'] . ' Â· ' . report_timestamp($event['acted_at'])) ?></small>
                    <?php if ($event['comments']): ?><p class="report-text"><?= e($event['comments']) ?></p><?php endif; ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
    <?php if (($latest['hr']['action'] ?? '')==='approve'): ?><p><strong>HR Approved</strong></p><?php endif; ?>
    <?php if (($latest['control']['action'] ?? '')==='approve'): ?><p><strong>Internal Control Completed</strong></p><?php endif; ?>
</section>
<?php if ($maySeeAllowance && $request['allowance'] && $request['type_code']==='annual'): ?>
<section class="card staff-panel">
    <h2>Annual leave allowance</h2>
    <?php if ($data['allowancePolicy']): ?>
        <p>Approved annual leave entitlement <strong><?= (int)$data['allowancePolicy']['annual_days'] ?> working days</strong></p>
        <p>Approved annual leave allowance <strong><?= e(ngn_amount($data['allowancePolicy']['allowance_amount'])) ?></strong></p>
        <p>Applicable policy effective <?= e($data['allowancePolicy']['position_version_from'] ?? $data['allowancePolicy']['effective_from'] ?? '') ?></p>
    <?php else: ?><p>Pending HR Classification — Allowance not established.</p><?php endif; ?>
    <?php if ($request['finance_request'] && (int)$request['finance_request']===(int)$request['id'] && $request['finance_amount']!==$request['allowance_amount']): ?>
        <p>Authorized adjusted allowance <strong><?= e(ngn_amount($request['finance_amount'])) ?></strong></p>
    <?php endif; ?>
    <?php if ($request['allowance_year']): ?><p>Entitlement year <?= (int)$request['allowance_year'] ?></p><?php endif; ?>
    <?php if ($request['allowance_paid_elsewhere']): ?>
        <p>This entitlement year's payment has already been recorded.
            <?php if ($data['own'] || Access::permits($data['principal'],EmployeeLeave::HR) || Access::permits($data['principal'],EmployeeLeave::PAYMENT)): ?>
                <a href="/leave/view?id=<?= (int)$request['allowance_paid_elsewhere'] ?>">View payment application</a>
            <?php endif; ?>
        </p>
    <?php else: ?>
        <p><?= e($request['payment_status']==='paid'?'Paid':($request['payment_status']==='outstanding'?'Not yet paid':'Awaiting final processing')) ?></p>
    <?php endif; ?>
    <?php if ($request['payment_date']): ?><p>Payment date <?= e($request['payment_date']) ?></p><?php endif; ?>
    <?php if ((int)$request['finance_request']===(int)$request['id']): ?>
        <?php if ($request['finance_reference']): ?><p>Payment reference <?= e($request['finance_reference']) ?></p><?php endif; ?>
        <?php if ($request['finance_remarks']): ?><p>Remarks <?= e($request['finance_remarks']) ?></p><?php endif; ?>
    <?php endif; ?>
    <?php if ($request['payer']): ?><p>Recorded by <?= e($request['payer']) ?></p><?php endif; ?>
    <?php if ($data['allowanceCorrections']): ?>
        <h3>Allowance correction history</h3>
        <ul>
            <?php foreach ($data['allowanceCorrections'] as $correction): ?>
                <li><?= e($correction['effective_from'] . ' · ' . ngn_amount($correction['previous_amount']) . ' → '
                    . ngn_amount($correction['corrected_amount']) . ' · ' . $correction['recorder'] . ' · ' . $correction['reason']) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if (!$control && !$data['own'] && $stage==='processed' && (int)$request['finance_request']===(int)$request['id'] && !$request['allowance_paid_elsewhere'] && Access::permits($data['principal'],EmployeeLeave::PAYMENT)): ?>
        <form method="post" action="<?= e($actionPath) ?>">
            <?php require $directory . '/auth/csrf.php'; ?>
            <input type="hidden" name="version" value="<?= (int)$request['version'] ?>">
            <?php if ($request['payment_status']!=='paid'): ?>
            <div class="form-field"><label for="payment-date">Payment date</label><input type="date" id="payment-date" name="payment_date" max="<?= e(date('Y-m-d')) ?>" value="<?= e($data['paymentInput']['payment_date'] ?? $request['payment_date'] ?? date('Y-m-d')) ?>"></div>
            <div class="form-field"><label for="payment-reference">Payment reference</label><input id="payment-reference" name="payment_reference" maxlength="250" value="<?= e($data['paymentInput']['payment_reference'] ?? $request['finance_reference'] ?? '') ?>"></div>
            <?php else: ?>
                <div class="form-field"><label for="payment-effective-date">Correction effective date</label>
                    <input id="payment-effective-date" type="date" name="effective_from" min="<?= e(date('Y-m-d')) ?>" value="<?= e(date('Y-m-d')) ?>">
                </div>
            <?php endif; ?>
            <div class="form-field"><label for="payment-remarks">Payment remarks or adjustment reason</label><textarea id="payment-remarks" name="comments" maxlength="2000"><?= e($data['paymentInput']['comments'] ?? $request['finance_remarks'] ?? '') ?></textarea></div>
            <div class="form-field"><label for="payment-adjustment">Authorized allowance adjustment (NGN)</label>
                    <input id="payment-adjustment" name="amount" type="number" min="0" max="999999999999.99" step="0.01"></div>
            <div class="report-actions">
                <?php if ($request['payment_status']!=='paid'): ?><button class="button" name="decision" value="paid">Record payment</button><button class="button button-secondary" name="decision" value="outstanding">Mark outstanding</button><?php endif; ?>
                <button class="button button-secondary" name="decision" value="adjust" data-confirm="Record this audited allowance adjustment?"><?= $request['payment_status']==='paid'?'Record correction':'Adjust allowance' ?></button>
            </div>
        </form>
    <?php elseif ($request['finance_request'] && (int)$request['finance_request']!==(int)$request['id'] && !$request['allowance_paid_elsewhere'] && ($data['own'] || Access::permits($data['principal'],EmployeeLeave::HR))): ?>
        <p>Allowance tracking for this calendar year is on <a href="/leave/view?id=<?= (int)$request['finance_request'] ?>">the designated annual application</a>.</p>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($data['balanceSummary']): require $directory . '/employee-leave/annual-summary.php'; endif; ?>
<?php if ($data['duty']): ?>
<section class="card staff-panel">
    <h2>Schedule and duty during requested leave</h2>
    <p>Duty shown from a submitted daily report reflects staff-recorded activity.</p>
    <div class="table-scroll" tabindex="0"><table class="hr-table">
        <thead><tr><th>Date</th><th>Schedule</th><th>Expected duty</th><th>Recorded duty</th><th>Leave</th></tr></thead>
        <tbody><?php foreach ($data['duty'] as $day): ?><tr><?php foreach ($day as $value): ?><td><?= e($value) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
    </table></div>
</section>
<?php endif; ?>
<?php
$mayCancel = ($data['own'] && !in_array($stage,['processed','rejected','cancelled'],true))
    || (!$data['own'] && $stage==='processed' && $request['payment_status']!=='paid' && Access::permits($data['principal'],EmployeeLeave::HR));
?>
<?php
$mayReroute = !$data['own'] && Access::permits($data['principal'],'hr_manage_organization','hr_manager')
    && Access::permits($data['principal'],EmployeeLeave::HR) && in_array($stage,['supervisor','hod','hr','control','final'],true);
?>
<?php if ($data['mayAct'] || $mayCancel || $mayReroute): ?>
<section class="card staff-panel">
    <h2><?= e($data['mayAct']?EmployeeLeave::STAGES[$stage]:($mayReroute?'Review routing':'Cancel application')) ?></h2>
    <form method="post" action="<?= e($actionPath) ?>">
        <?php require $directory . '/auth/csrf.php'; ?>
        <input type="hidden" name="version" value="<?= (int)$request['version'] ?>">
        <div class="form-field"><label for="leave-comments"><?= $stage==='control'?'Checking outcome or clarification':'Comments or decision reason' ?></label>
            <textarea id="leave-comments" name="comments" maxlength="2000"<?= $stage==='control'?' required':'' ?>></textarea>
            <small>A reason is required for a return, rejection, or cancellation.</small>
        </div>
        <div class="report-actions">
            <?php if ($data['mayAct']): ?>
                <button class="button" name="decision" value="approve" data-confirm="Record this approval action?"><?= e(match($stage) {'control'=>'Complete checking','final'=>'Finalize leave',default=>'Approve'}) ?></button>
                <button class="button button-secondary" name="decision" value="return"><?= $stage==='control'?'Return to HR':'Return for correction' ?></button>
                <?php if ($stage!=='control'): ?><button class="button button-secondary" name="decision" value="reject" data-confirm="Reject this leave request?">Reject</button><?php endif; ?>
            <?php endif; ?>
            <?php if ($mayReroute): ?><button class="button button-secondary" name="decision" value="reroute"
                data-confirm="Correct the pending routing and keep completed decisions?">Correct pending routing</button><?php endif; ?>
            <?php if ($mayCancel): ?><button class="button button-secondary" name="decision" value="cancel" data-confirm="Cancel this leave application?">Cancel application</button><?php endif; ?>
        </div>
    </form>
</section>
<?php endif; ?>
<section class="card staff-panel">
    <h2>Decision history</h2>
    <div class="table-scroll" tabindex="0"><table class="hr-table">
        <thead><tr><th>Revision</th><th>Stage</th><th>Action</th><th>Recorded by</th><th>Date and time</th><th>Comments</th></tr></thead>
        <tbody><?php foreach ($history as $event): if (!$maySeeAllowance && $event['stage']==='payment') continue; ?>
            <tr><td><?= (int)$event['revision'] ?></td>
                <td><?= e(EmployeeLeave::STAGES[$event['stage']] ?? ucfirst($event['stage'])) ?></td><td><?= e(ucfirst($event['action'])) ?></td>
                <td><?= e($event['actor']) ?><?php if ($event['actor_role']): ?><small><?= e(ucwords(str_replace('_',' ',$event['actor_role']))) ?></small><?php endif; ?></td><td><?= e(report_timestamp($event['acted_at'])) ?></td><td class="report-text"><?= e($event['comments'] ?? 'â€”') ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
</section>
