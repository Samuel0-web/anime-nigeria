// resources/js/admin/audit-logs.js
// Read-only audit log viewer. Filtering and pagination run on the server; everything is rendered
// with textContent, never innerHTML, so log data can't inject markup.
import { api } from '../modules/api';
import { formatDate } from '../modules/user-time';
import { initSelect } from '../modules/select-menu';

const OUTCOME_LABELS = { success: 'Success', failure: 'Failed', denied: 'Denied' };
const OUTCOME_OPTIONS = [
    { value: '', label: 'Any outcome' },
    { value: 'success', label: 'Success' },
    { value: 'failure', label: 'Failure' },
    { value: 'denied', label: 'Denied' },
];

function humanize(key) {
    const text = key.replace(/_/g, ' ');
    return text.charAt(0).toUpperCase() + text.slice(1);
}

function formatValue(value) {
    if (Array.isArray(value)) return value.join(', ');
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';
    return String(value);
}

function cell(label, className = '') {
    const td = document.createElement('td');
    td.dataset.label = label;
    if (className) td.className = className;
    return td;
}

export function initAuditLogs() {
    const root = document.getElementById('adminAudit');
    if (!root) return;

    const endpoint = root.dataset.auditEndpoint;
    const form = root.querySelector('#auditFilters');
    const applyBtn = root.querySelector('[data-audit-apply]');
    const clearBtn = root.querySelector('[data-audit-clear]');
    const body = root.querySelector('[data-audit-body]');
    const panel = root.querySelector('[data-audit-panel]');
    const emptyEl = root.querySelector('[data-audit-empty]');
    const errorEl = root.querySelector('[data-audit-error]');
    const summaryEl = root.querySelector('[data-audit-summary]');
    const pageEl = root.querySelector('[data-audit-page]');
    const prevBtn = root.querySelector('[data-audit-prev]');
    const nextBtn = root.querySelector('[data-audit-next]');
    const filterSelects = ['action', 'resource', 'outcome'].map((name) => {
        const wrapper = root.querySelector(`[data-audit-select="${name}"]`);
        const input = form.querySelector(`[name="${name}"]`);
        const options = name === 'outcome' ? OUTCOME_OPTIONS : JSON.parse(wrapper.dataset.options);
        const select = initSelect(wrapper, {
            options,
            value: input.value,
            title: name === 'action' ? 'Event' : name === 'resource' ? 'Resource' : 'Outcome',
            onChange: (value) => { input.value = value; },
        });

        return { input, select };
    });

    let page = 1;
    let pages = 1;
    let sequence = 0; // ignores out-of-order responses

    function setError(message) {
        errorEl.textContent = message || '';
        errorEl.hidden = !message;
    }

    function setLoading(loading) {
        panel.setAttribute('aria-busy', String(loading));
        panel.classList.toggle('is-loading', loading);
        applyBtn.disabled = loading;
        clearBtn.disabled = loading;
        prevBtn.disabled = loading || page <= 1;
        nextBtn.disabled = loading || page >= pages;
    }

    function details(item) {
        const dl = document.createElement('dl');
        dl.className = 'akd-admin-audit__details';
        const rows = [
            ['Event code', item.action],
            ['Request', item.request_id],
            ['IP address', item.ip_address],
            ['Actor role', item.actor_role],
            ...Object.entries(item.metadata || {}).map(([key, value]) => [humanize(key), formatValue(value)]),
        ].filter(([, value]) => value !== null && value !== undefined && value !== '');

        rows.forEach(([key, value]) => {
            const dt = document.createElement('dt');
            const dd = document.createElement('dd');
            dt.textContent = key;
            dd.textContent = String(value);
            dl.append(dt, dd);
        });

        return dl;
    }

    function renderRow(item, index) {
        const main = document.createElement('tr');
        main.className = 'akd-admin-audit__row';
        const detailsId = `auditDetails-${item.id}`;

        const when = cell('When');
        const time = document.createElement('time');
        time.dateTime = item.at;
        time.textContent = formatDate(item.at, { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        when.appendChild(time);

        const actor = cell('Actor');
        actor.textContent = item.actor;

        const event = cell('Event');
        event.textContent = item.action_label;

        const resource = cell('Resource');
        resource.textContent = item.resource_id ? `${item.resource_label} · ${item.resource_id}` : item.resource_label;

        const outcome = cell('Outcome');
        const badge = document.createElement('span');
        badge.className = `akd-admin-outcome akd-admin-outcome--${item.outcome}`;
        badge.textContent = OUTCOME_LABELS[item.outcome] ?? item.outcome;
        outcome.appendChild(badge);

        const toggleCell = cell('Details', 'akd-admin-audit__toggle-cell');
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'akd-admin-btn akd-admin-btn--ghost';
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-controls', detailsId);
        toggle.textContent = 'Details';
        toggleCell.appendChild(toggle);

        main.append(when, actor, event, resource, outcome, toggleCell);

        const detailRow = document.createElement('tr');
        detailRow.className = 'akd-admin-audit__detail-row';
        detailRow.id = detailsId;
        detailRow.hidden = true;
        const detailCell = document.createElement('td');
        detailCell.colSpan = 6;
        detailCell.appendChild(details(item));
        detailRow.appendChild(detailCell);

        toggle.addEventListener('click', () => {
            const open = detailRow.hidden;
            detailRow.hidden = !open;
            toggle.setAttribute('aria-expanded', String(open));
            toggle.textContent = open ? 'Hide' : 'Details';
        });

        body.append(main, detailRow);
    }

    function render(data) {
        body.replaceChildren();
        data.items.forEach(renderRow);
        page = data.page;
        pages = data.pages;
        emptyEl.hidden = data.items.length > 0;
        panel.querySelector('table').hidden = data.items.length === 0;
        summaryEl.textContent = data.total === 0 ? '' : `${data.total.toLocaleString()} record${data.total === 1 ? '' : 's'}`;
        pageEl.textContent = `Page ${data.page} of ${data.pages}`;
    }

    async function load() {
        const current = ++sequence;
        const params = new URLSearchParams();

        new FormData(form).forEach((value, key) => {
            if (typeof value === 'string' && value.trim() !== '') params.set(key, value.trim());
        });

        params.set('page', String(page));
        setError('');
        setLoading(true);

        try {
            const result = await api(`${endpoint}?${params}`, { method: 'GET' });
            if (current !== sequence) return;

            if (result.success === false) {
                setError(Object.values(result.errors || {})[0] || result.message || 'Unable to load the audit log.');
                return;
            }

            render(result.data);
        } catch (err) {
            if (current !== sequence) return;
            setError(err.data?.message || 'Unable to load the audit log. Check your connection and try again.');
        } finally {
            if (current === sequence) setLoading(false);
        }
    }

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        page = 1;
        load();
    });

    clearBtn.addEventListener('click', () => {
        form.reset();
        filterSelects.forEach(({ input, select }) => {
            input.value = '';
            select.setValue('');
        });
        page = 1;
        load();
    });

    prevBtn.addEventListener('click', () => { if (page > 1) { page -= 1; load(); } });
    nextBtn.addEventListener('click', () => { if (page < pages) { page += 1; load(); } });

    load();
}