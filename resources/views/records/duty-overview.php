<?php $duty = $data['dutySchedule'] ?? null; ?>
<?php if ($duty !== null): ?>
<section class="card staff-panel duty-overview" id="duty-schedule" aria-labelledby="duty-schedule-title">
    <div class="report-heading">
        <h2 id="duty-schedule-title"><?= e($duty['title']) ?></h2>
        <?php if (!$duty['error']): ?><span><?= e($duty['week']->format('j M Y') . ' – ' . $duty['week']->modify('+6 days')->format('j M Y')) ?></span><?php endif; ?>
    </div>
    <?php if ($duty['error']): ?>
        <p class="alert" role="alert"><?= e($duty['error']) ?></p>
        <a href="<?= e($duty['path']) ?>#duty-schedule">Reset schedule filters</a>
    <?php else: ?>
        <?php
        $link = static function (array $changes) use ($duty): string {
            $query = array_filter($changes + $duty['query'], static fn ($value): bool => $value !== '' && $value !== 0);
            return $duty['path'] . '?' . http_build_query($query) . '#duty-schedule';
        };
        ?>
        <nav class="duty-week-links" aria-label="Schedule week shortcuts">
            <?php foreach (['Previous week' => $duty['week']->modify('-7 days'), 'Current week' => $duty['current'],
                'Next week' => $duty['week']->modify('+7 days')] as $label => $week): ?>
                <a class="button button-secondary" href="<?= e($link(['duty_week' => $week->format('o-\WW'), 'duty_date' => ''])) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <form class="hr-filters" method="get" action="<?= e($duty['path']) ?>#duty-schedule">
            <div class="form-field">
                <label for="duty-week">Reporting week</label>
                <input id="duty-week" name="duty_week" type="week" value="<?= e($duty['week']->format('o-\WW')) ?>">
            </div>
            <?php if ($duty['hr']): ?>
                <div class="form-field">
                    <label for="duty-date">Duty date</label>
                    <input id="duty-date" name="duty_date" type="date" value="<?= e($duty['date']) ?>">
                </div>
                <div class="form-field">
                    <label for="duty-department">Department</label>
                    <select id="duty-department" name="duty_department">
                        <option value="">All departments</option>
                        <?php foreach ($duty['departments'] as $department): ?>
                            <option value="<?= (int) $department['id'] ?>"<?= (int) $department['id'] === $duty['department'] ? ' selected' : '' ?>><?= e($department['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="form-field">
                <label for="duty-staff">Staff member</label>
                <select id="duty-staff" name="duty_staff">
                    <option value="">All staff</option>
                    <?php foreach ($duty['options'] as $person): ?>
                        <option value="<?= (int) $person['id'] ?>"<?= (int) $person['id'] === $duty['staff'] ? ' selected' : '' ?>><?= e($person['name'] . ($person['staff_id'] ? ' · ' . $person['staff_id'] : '')) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-field">
                <label for="duty-status">Schedule status</label>
                <select id="duty-status" name="duty_status">
                    <?php foreach ($duty['statuses'] as $value => $label): ?>
                        <option value="<?= e($value) ?>"<?= $value === $duty['status'] ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-field">
                <label for="duty-filter">Duty or exemption</label>
                <select id="duty-filter" name="duty_filter">
                    <?php foreach ($duty['filters'] as $value => $label): ?>
                        <option value="<?= e($value) ?>"<?= $value === $duty['filter'] ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button class="button" type="submit" name="duty_mode" value="week">Show week</button>
            <?php if ($duty['hr']): ?><button class="button button-secondary" type="submit" name="duty_mode" value="date">Show duty date</button><?php endif; ?>
        </form>
        <?php if (!$duty['people']): ?>
            <p>No staff schedules match these filters.</p>
        <?php endif; ?>
        <div class="duty-roster">
            <?php foreach ($duty['people'] as $person): ?>
                <article class="duty-person" data-duty-staff="<?= (int) $person['user_id'] ?>" data-duty-status="<?= e($person['schedule_status']) ?>">
                    <div class="duty-person-heading">
                        <span class="profile-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($person['name'], 0, 1))) ?></span>
                        <div>
                            <h3><a href="<?= e($duty['individual'] . '?' . http_build_query(['staff' => $person['user_id'], 'week' => $duty['week']->format('o-\WW')])) ?>"><?= e($person['name']) ?></a></h3>
                            <p><?= e($person['department'] ?? 'Unassigned department') ?> · <?= e($person['job_title'] ?? 'Position unavailable') ?></p>
                        </div>
                        <p class="duty-person-state">
                            <strong><?= e($person['schedule_status'] === 'missing' ? 'Schedule missing' : $duty['statuses'][$person['schedule_status']]) ?></strong>
                            <?php if ($person['schedule_state']): ?> · <?= e(ucfirst($person['schedule_state'])) ?>
                            <?php elseif (in_array($person['saved_status'], ['draft', 'cancelled'], true)): ?> · <?= e(ucfirst($person['saved_status'])) ?>
                            <?php endif; ?>
                            <?php if (!$person['is_active']): ?><span>Inactive account</span><?php endif; ?>
                            <?php if ($person['leave_today']): ?><span>On approved leave today</span><?php endif; ?>
                        </p>
                    </div>
                    <ul class="duty-days">
                        <?php foreach ($duty['dates'] as $date => $label): ?>
                            <?php
                            $day = $person['days'][$date] ?? [];
                            $state = match (true) {
                                !empty($day['on_leave']) => 'leave',
                                !empty($day['approved_absence']) => 'absence',
                                !empty($day['scheduled']) => 'scheduled',
                                $person['schedule_status'] === 'missing' => 'missing',
                                default => 'off',
                            };
                            ?>
                            <li class="duty-day" data-duty-day="<?= e($date) ?>" data-duty-state="<?= e($state) ?>"<?= $date === $duty['today'] ? ' aria-current="date"' : '' ?>>
                                <time datetime="<?= e($date) ?>"><?= e($label) ?></time>
                                <strong><?= e(match ($state) {
                                    'scheduled' => 'Scheduled', 'leave' => 'Approved leave', 'absence' => 'Approved absence exemption',
                                    'missing' => 'Schedule missing', default => 'Not scheduled',
                                }) ?></strong>
                                <?php if ($state === 'leave' && !empty($day['approved_absence'])): ?><span>Approved absence exemption</span><?php endif; ?>
                                <?php if (in_array($state, ['leave', 'absence'], true) && $person['schedule_status'] !== 'missing'): ?>
                                    <span><?= $day['scheduled'] ? 'Originally scheduled' : 'Not scheduled' ?></span>
                                <?php endif; ?>
                                <?php if (!empty($day['approved_absence']) && !empty($day['actual'])): ?><span>Report filed for this date</span><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if ($duty['pages'] > 1): ?>
            <nav class="duty-week-links hr-pagination" aria-label="Staff schedules pagination">
                <?php if ($duty['page'] > 1): ?><a href="<?= e($link(['duty_page' => $duty['page'] - 1])) ?>">Previous page</a><?php endif; ?>
                <span>Page <?= $duty['page'] ?> of <?= $duty['pages'] ?> · <?= $duty['total'] ?> staff</span>
                <?php if ($duty['page'] < $duty['pages']): ?><a href="<?= e($link(['duty_page' => $duty['page'] + 1])) ?>">Next page</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
