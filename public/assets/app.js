const root = document.documentElement;
const systemTheme = window.matchMedia('(prefers-color-scheme: dark)');
let themePreference;
try {
    themePreference = localStorage.getItem('dtrms-theme');
} catch {
    // The browser can disable persistent storage.
}
function applyTheme() {
    root.dataset.theme = ['light', 'dark'].includes(themePreference) ? themePreference : (systemTheme.matches ? 'dark' : 'light');
}
applyTheme();

document.addEventListener('DOMContentLoaded', initializePortal);

function initializePortal() {
    initializeAccountPositions();
    for (const input of document.querySelectorAll('input[type="password"]')) {
        const fieldName = input.labels?.[0]?.textContent.trim().toLowerCase() || 'password';
        const row = document.createElement('div');
        row.className = 'password-control';
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'button button-secondary';
        if (input.id) toggle.setAttribute('aria-controls', input.id);

        function setVisible(visible) {
            input.type = visible ? 'text' : 'password';
            const action = visible ? 'Hide' : 'Show';
            toggle.textContent = action;
            toggle.setAttribute('aria-label', action + ' ' + fieldName);
        }

        setVisible(false);
        toggle.addEventListener('click', () => setVisible(input.type === 'password'));
        input.before(row);
        row.append(input, toggle);
    }

    const reportForm = document.querySelector('.staff-report-form');
    if (reportForm) {
        const loaded = performance.now();
        const serverTime = Number(reportForm.dataset.reportNow) * 1000;
        const lagos = new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Africa/Lagos', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', hourCycle: 'h23'
        });
        const reportDate = reportForm.querySelector('#report_date');
        const manual = reportForm.querySelector('[data-manual-end]');
        const end = manual.querySelector('input');
        const manualStart = reportForm.querySelector('[data-manual-start]');
        const start = manualStart.querySelector('input');
        const information = reportForm.querySelector('#additional_information');
        const earlyWarning = reportForm.querySelector('#report-early-warning');
        const backdatedWarning = reportForm.querySelector('#report-backdated-warning');
        function syncReportTimes() {
            const parts = Object.fromEntries(lagos.formatToParts(serverTime + performance.now() - loaded)
                .map(({ type, value }) => [type, value]));
            const today = [parts.year, parts.month, parts.day].join('-');
            const selected = reportDate.value;
            const needsEnd = selected !== '' && selected !== today && reportForm.dataset.fixedEnd !== '1';
            const needsStart = selected !== '' && selected < today && reportForm.dataset.fixedEnd !== '1';
            manualStart.hidden = !needsStart;
            start.disabled = !needsStart;
            start.required = needsStart;
            end.labels[0].textContent = needsStart ? 'Historical Time Ended' : 'Time ended';
            reportForm.querySelector('[data-automatic-start]').hidden = needsStart;
            manual.hidden = !needsEnd;
            end.disabled = !needsEnd;
            end.required = needsEnd;
            reportForm.querySelector('[data-automatic-end]').hidden = needsEnd;
            earlyWarning.hidden = selected !== today || Number(parts.hour) >= 17;
            backdatedWarning.hidden = selected === '' || selected >= today;
            information.required = !earlyWarning.hidden || !backdatedWarning.hidden;
            information.setAttribute('aria-describedby', [
                'additional-information-hint', !earlyWarning.hidden && earlyWarning.id, !backdatedWarning.hidden && backdatedWarning.id
            ].filter(Boolean).join(' '));
        }
        syncReportTimes();
        reportDate.addEventListener('change', syncReportTimes);
        window.setInterval(syncReportTimes, 1000);
        reportForm.addEventListener('submit', (event) => {
            if (event.submitter?.value !== 'submit') return;
            for (const field of reportForm.querySelectorAll('textarea[required]')) {
                if (field.value.trim() !== '') continue;
                field.value = '';
                field.reportValidity();
                event.preventDefault();
                return;
            }
        });
    }

    const leaveForm = document.querySelector('[data-employee-leave]');
    if (leaveForm) {
        const type = leaveForm.querySelector('#leave-type');
        const start = leaveForm.querySelector('#leave-start');
        const end = leaveForm.querySelector('#leave-end');
        const documentInput = leaveForm.querySelector('#leave-document');
        const output = leaveForm.querySelector('[data-leave-days]');
        let pending;
        async function calculate() {
            pending?.abort();
            documentInput.required = documentInput.dataset.existingDocument !== '1'
                && type.selectedOptions[0]?.dataset.documentRequired === '1';
            if (!type.value || !start.value || !end.value) {
                output.textContent = 'Choose a leave type and dates to calculate working days.';
                return;
            }
            const request = new AbortController();
            pending = request;
            output.textContent = 'Calculating working days…';
            const query = new URLSearchParams({ type: type.value, start: start.value, end: end.value });
            try {
                const response = await fetch('/leave/days?' + query, {
                    headers: { Accept: 'application/json' }, signal: request.signal
                });
                const data = await response.json();
                if (!request.signal.aborted) {
                    if (response.ok) documentInput.required = documentInput.dataset.existingDocument !== '1' && data.document_required;
                    output.textContent = response.ok
                        ? data.days + ' working ' + (data.days === 1 ? 'day' : 'days') + ' requested · ' + data.calendar_days + ' calendar days'
                        : (data.error ?? 'Working days could not be calculated.');
                }
            } catch (error) {
                if (error.name !== 'AbortError') output.textContent = 'Working days could not be calculated. Try changing the dates again.';
            }
        }
        [type, start, end].forEach(field => field.addEventListener('change', calculate));
        calculate();
    }

    document.querySelector('[data-print-report]')?.addEventListener('click', () => window.print());
    const themeButton = document.querySelector('[data-theme-toggle]');
    function updateTheme() {
        applyTheme();
        if (themeButton) {
            themeButton.textContent = root.dataset.theme === 'dark' ? 'Use light theme' : 'Use dark theme';
        }
        document.dispatchEvent(new Event('portal-theme-change'));
    }
    systemTheme.addEventListener('change', updateTheme);
    if (themeButton) {
        themeButton.hidden = false;
        updateTheme();
        themeButton.addEventListener('click', () => {
            themePreference = root.dataset.theme === 'dark' ? 'light' : 'dark';
            try { localStorage.setItem('dtrms-theme', themePreference); } catch {}
            updateTheme();
        });
    }

    const popovers = [...document.querySelectorAll('.topbar details')];
    for (const popover of popovers) {
        popover.addEventListener('toggle', () => {
            if (popover.open) popovers.filter((item) => item !== popover).forEach((item) => { item.open = false; });
        });
    }
    document.addEventListener('click', (event) => {
        popovers.filter((item) => item.open && !item.contains(event.target)).forEach((item) => { item.open = false; });
    });
    document.addEventListener('keydown', (event) => {
        const open = popovers.find((item) => item.open && item.contains(document.activeElement));
        if (open && event.key === 'Escape') {
            open.open = false;
            open.querySelector('summary').focus();
        }
    });

    const sidebar = document.querySelector('#sidebar');
    const menu = document.querySelector('.menu-toggle');

    if (sidebar && menu) {
        document.documentElement.classList.add('has-js');

        function setMenuOpen(open) {
            sidebar.classList.toggle('is-open', open);
            menu.setAttribute('aria-expanded', String(open));
        }

        menu.addEventListener('click', () => {
            const open = menu.getAttribute('aria-expanded') === 'false';
            setMenuOpen(open);
            if (open) sidebar.querySelector('nav a')?.focus();
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && menu.getAttribute('aria-expanded') === 'true' && menu.offsetWidth > 0) {
                setMenuOpen(false);
                menu.focus();
            }
        });
    }

    const confirmation = document.querySelector('#confirm-action');
    if (typeof HTMLDialogElement !== 'undefined' && confirmation instanceof HTMLDialogElement
        && typeof confirmation.showModal === 'function') {
        let pendingForm = null;
        let pendingSubmitter = null;
        let confirmedForm = null;

        document.addEventListener('submit', (event) => {
            const form = event.target;
            if (event.defaultPrevented || !(form instanceof HTMLFormElement) || confirmedForm === form) {
                return;
            }
            const message = event.submitter?.dataset.confirm || form.dataset.confirm;
            if (!message) {
                return;
            }
            event.preventDefault();
            pendingForm = form;
            pendingSubmitter = event.submitter;
            confirmation.returnValue = '';
            const selectedDates = event.submitter?.hasAttribute('data-weekly-confirm')
                ? new FormData(form).getAll('days[]') : [];
            confirmation.querySelector('[data-confirm-message]').textContent = selectedDates.length
                ? message + ' Selected dates: ' + selectedDates.join(', ') + '.' : message;
            confirmation.querySelector('[data-confirm-submit]').textContent = event.submitter?.textContent.trim() || 'Confirm';
            confirmation.showModal();
        });

        confirmation.addEventListener('close', () => {
            const form = pendingForm;
            const submitter = pendingSubmitter;
            pendingForm = null;
            pendingSubmitter = null;
            if (form && confirmation.returnValue === 'confirm') {
                confirmedForm = form;
                form.requestSubmit(submitter || undefined);
                confirmedForm = null;
            } else {
                submitter?.focus();
            }
        });
    }

    const notifications = document.querySelector('[data-notifications]');
    if (notifications) {
        const list = notifications.querySelector('[data-notification-items]');
        const count = notifications.querySelector('[data-unread]');
        const status = notifications.querySelector('[data-notification-status]');
        let requestNumber = 0;

        function renderNotifications(data) {
            count.hidden = data.unread === 0;
            count.textContent = data.unread > 99 ? '99+' : String(data.unread);
            notifications.querySelector('summary').setAttribute('aria-label', data.unread ? `Notifications, ${data.unread} unread` : 'Notifications');
            document.querySelectorAll('[data-mark-all]').forEach((button) => { button.disabled = data.unread === 0; });
            list.replaceChildren();
            list.setAttribute('aria-busy', 'false');
            status.textContent = data.items.length ? '' : 'No notifications.';
            for (const item of data.items) {
                const row = document.createElement('li');
                row.classList.toggle('is-unread', item.unread);
                const label = document.createElement('strong');
                label.textContent = item.message;
                row.append(label);
                const date = document.createElement('small');
                date.textContent = item.date;
                row.append(date);
                if (item.url) {
                    const link = document.createElement('a');
                    link.href = item.url;
                    link.textContent = 'Open';
                    row.append(link);
                }
                if (item.unread) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'button button-secondary';
                    button.textContent = 'Mark as read';
                    button.addEventListener('click', () => saveRead('/notifications/read',
                        new URLSearchParams({ csrf: notifications.dataset.csrf, id: item.id }), button));
                    row.append(button);
                }
                list.append(row);
            }
        }

        async function notificationRequest(url, options = {}) {
            const current = ++requestNumber;
            const response = await fetch(url, { headers: { Accept: 'application/json' }, ...options });
            const isJson = response.headers.get('Content-Type')?.includes('application/json');
            const data = isJson ? await response.json() : null;
            if (!response.ok || !data) {
                throw new Error(data?.error?.message || 'Notifications are temporarily unavailable.');
            }
            if (current === requestNumber) {
                renderNotifications(data);
            }
        }

        function refreshNotifications() {
            notificationRequest('/notifications/feed').catch(error => {
                list.setAttribute('aria-busy', 'false');
                status.textContent = error.message;
            });
        }

        async function saveRead(url, body, button) {
            button.disabled = true;
            const feedback = document.querySelector('[data-inbox-feedback]') || status;
            try {
                await notificationRequest(url, { method: 'POST', body });
                feedback.textContent = 'Read status updated.';
                const id = body.get('id');
                for (const row of document.querySelectorAll('[data-notification-row]')) {
                    if (id === null || row.dataset.notificationRow === id) {
                        row.querySelector('[data-notification-write]')?.remove();
                        row.classList.remove('is-unread');
                    }
                }
            } catch (error) {
                feedback.textContent = error.message;
                button.disabled = false;
            }
        }

        document.addEventListener('submit', (event) => {
            const form = event.target;
            if (form instanceof HTMLFormElement && form.hasAttribute('data-notification-write')) {
                const button = form.querySelector('button');
                if (button) {
                    event.preventDefault();
                    saveRead(form.action, new URLSearchParams(new FormData(form)), button);
                }
            }
        });
        notifications.addEventListener('toggle', () => {
            if (notifications.open) {
                refreshNotifications();
            }
        });
        refreshNotifications();
        window.setInterval(() => {
            if (!document.hidden) {
                refreshNotifications();
            }
        }, 60000);
    }

    const reportingCharts = document.querySelector('[data-report-charts]');
    if (reportingCharts && typeof window.Chart === 'function') {
        const charts = JSON.parse(reportingCharts.dataset.reportCharts);
        const chartPalette = () => {
            const style = getComputedStyle(root);
            return ['--chart-primary', '--chart-secondary', '--chart-tertiary', '--muted', '--border']
                .map((name) => style.getPropertyValue(name).trim());
        };

        for (const canvas of reportingCharts.querySelectorAll('canvas[data-chart]')) {
            const [type, labels, series] = charts[canvas.dataset.chart];
            const horizontal = canvas.dataset.chart === 'departments';
            const colors = chartPalette();
            const chart = new window.Chart(canvas, {
                type,
                data: {
                    labels,
                    datasets: Object.entries(series).map(([label, values], index) => ({
                        label,
                        data: values,
                        borderColor: colors[index],
                        backgroundColor: colors[index],
                        borderRadius: type === 'bar' ? 3 : 0,
                        tension: 0.25,
                        pointRadius: labels.length > 40 ? 0 : 2,
                    })),
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    indexAxis: horizontal ? 'y' : 'x',
                    animation: false,
                    color: colors[3],
                    plugins: { legend: { display: Object.keys(series).length > 1 } },
                    scales: {
                        [horizontal ? 'x' : 'y']: { beginAtZero: true, ticks: { precision: 0 } },
                        [horizontal ? 'y' : 'x']: { ticks: { maxTicksLimit: horizontal ? 10 : 12 } },
                    },
                },
            });
            function recolor() {
                const palette = chartPalette();
                chart.options.color = palette[3];
                for (const axis of Object.values(chart.options.scales)) {
                    axis.ticks.color = palette[3];
                    axis.grid.color = palette[4];
                }
                chart.data.datasets.forEach((dataset, index) => {
                    dataset.borderColor = palette[index];
                    dataset.backgroundColor = palette[index];
                });
                chart.update('none');
            }
            recolor();
            document.addEventListener('portal-theme-change', recolor);
        }
    }

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (event.defaultPrevented || !(form instanceof HTMLFormElement) || form.method === 'dialog'
            || form.target || form.hasAttribute('data-download')) return;
        if (form.hasAttribute('data-submitting')) {
            event.preventDefault();
            return;
        }
        form.setAttribute('data-submitting', '');
        form.setAttribute('aria-busy', 'true');
        event.submitter?.classList.add('is-submitting');
    });
    window.addEventListener('pageshow', () => {
        document.querySelectorAll('[data-submitting]').forEach((form) => {
            form.removeAttribute('data-submitting');
            form.removeAttribute('aria-busy');
            form.querySelector('.is-submitting')?.classList.remove('is-submitting');
        });
    });
}

function initializeAccountPositions() {
    const date = document.querySelector('#account-position-date');
    const position = document.querySelector('#account-position');
    const status = document.querySelector('#account-position-status');
    if (!date || !position || !status) return;

    let pending;
    date.addEventListener('change', async () => {
        pending?.abort();
        if (!date.value || !date.checkValidity()) return;
        const request = new AbortController();
        pending = request;
        status.textContent = 'Loading positions for the effective date…';
        try {
            const query = new URLSearchParams({effective_from: date.value});
            const response = await fetch('/hr-manager/staff/position-options?' + query, {
                headers: {Accept: 'application/json'}, signal: request.signal,
            });
            if (!response.ok) throw new Error('Position lookup failed');
            const options = await response.json();
            if (pending !== request) return;

            const selected = position.value;
            position.replaceChildren(new Option('Leave pending classification', ''));
            for (const option of options) {
                position.add(new Option(option.label, option.id));
            }
            position.value = options.some(option => String(option.id) === selected) ? selected : '';
            status.textContent = options.length ? '' : 'No active positions for this date.';
        } catch (error) {
            if (error.name !== 'AbortError') {
                status.textContent = 'Could not refresh positions. The server will validate the selection when you save.';
            }
        }
    });
}
