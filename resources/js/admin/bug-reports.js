// resources/js/admin/bug-reports.js
// Bug Reports admin: one list (status chips, database search, pagination, bulk delete) and a detail modal
// (report, screenshots, status changes, delete). Toasts never include member text.

import { api, handleApiError } from '../modules/api';
import { success, error as notifyError, warning } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useModal } from '../modules/modal';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { initSelect } from '../modules/select-menu';
import { collapseSpaces, escapeHtml, setFieldError, clearFieldError } from './form-utils';
import { initLightbox } from '../modules/lightbox';

const API = '/admin/api/bug-reports';
const SEARCH_DEBOUNCE_MS = 300;
const STATUS_LABELS = { new: 'New', investigating: 'Investigating', resolved: 'Resolved', closed: 'Closed' };
// Reuses the Blog's existing status colours (scheduled / draft / published / archived).
const STATUS_CLASS = { new: 'scheduled', investigating: 'draft', resolved: 'published', closed: 'archived' };
const REASON_LABELS = { wont_fix: "Won't fix", duplicate: 'Duplicate', cannot_reproduce: 'Cannot reproduce' };
const dateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' });
const dateTimeFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
const plural = (count, one, many) => `${count} ${count === 1 ? one : many}`;

function parseIso(value) {
    const d = new Date(value);
    return Number.isNaN(d.getTime()) ? null : d;
}

const formatDate = (iso) => { const d = parseIso(iso); return d ? dateFormatter.format(d) : ''; };
const formatDateTime = (iso) => { const d = parseIso(iso); return d ? dateTimeFormatter.format(d) : ''; };
const formatSize = (bytes) => (bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`);

const statusPill = (status) => `<span class="akd-bl-status akd-bl-status--${STATUS_CLASS[status] || 'draft'}">${escapeHtml(STATUS_LABELS[status] || status)}</span>`;

const DETAIL_TEMPLATE = `
  <div class="akd-br__summary" data-summary></div>

  <section class="akd-br__section">
    <h3 class="akd-br__heading">What happened</h3>
    <p class="akd-br__text" data-description></p>
    <p class="akd-br__page" data-page-line hidden>Page: <span data-page></span></p>
  </section>

  <section class="akd-br__section" data-shots-section hidden>
    <h3 class="akd-br__heading">Screenshots</h3>
    <ul class="akd-br__shots" data-shots></ul>
  </section>

  <section class="akd-br__section">
    <h3 class="akd-br__heading">Status</h3>
    <div class="akd-br__status">
      <div class="akd-admin-field" data-field="status">
        <span class="akd-admin-field__label" id="brStatusLabel">Status</span>
        <div class="akd-select" data-status-select>
          <button type="button" class="akd-admin-field__input akd-select__trigger" aria-haspopup="listbox" aria-expanded="false" aria-labelledby="brStatusLabel">
            <span class="akd-select__label" data-select-label></span>
            <i class="fa-solid fa-chevron-down akd-select__chevron" aria-hidden="true"></i>
          </button>
        </div>
        <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
      </div>
      <div class="akd-admin-field" data-field="close_reason" data-reason-field hidden>
        <span class="akd-admin-field__label" id="brReasonLabel">Why is it being closed?</span>
        <div class="akd-select" data-reason-select>
          <button type="button" class="akd-admin-field__input akd-select__trigger" aria-haspopup="listbox" aria-expanded="false" aria-labelledby="brReasonLabel">
            <span class="akd-select__label" data-select-label></span>
            <i class="fa-solid fa-chevron-down akd-select__chevron" aria-hidden="true"></i>
          </button>
        </div>
        <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
      </div>
      <div class="akd-br__status-actions">
        <button type="button" class="akd-admin-btn akd-admin-btn--primary" data-apply>Update status</button>
        <button type="button" class="akd-admin-btn" data-reopen hidden>Reopen as Investigating</button>
      </div>
    </div>
    <ol class="akd-br__timeline" data-timeline></ol>
    <p class="akd-admin-field__hint" data-retention></p>
  </section>

  <details class="akd-br__tech">
    <summary>Technical details</summary>
    <dl class="akd-br__diag" data-diag></dl>
  </details>`;

export function initAdminBugReports() {
    const root = document.getElementById('akdBugs');
    const dataEl = document.getElementById('akdBugsData');
    if (!root || !dataEl) return;
    initLightbox();
    const boot = JSON.parse(dataEl.textContent || '{}');
    const modal = useModal();
    const confirmDialog = useConfirmDialog();

    const state = {
        busy: false,
        items: boot.items || [],
        has_more: Boolean(boot.has_more),
        page: 1,
        loading: false,
        error: Boolean(boot.loadError),
        seq: 0,
        loaded: true,
        counts: boot.counts || { new: 0, investigating: 0, resolved: 0, closed: 0 },
        filters: { status: '', q: '' },
        selected: new Set(),
        last: null,
    };
    const pendingDelete = new Set();

    const els = {
        summary: root.querySelector('[data-summary]'),
        head: root.querySelector('[data-list-head]'),
        selectAll: root.querySelector('[data-select-all]'),
        list: root.querySelector('[data-list]'),
        skeleton: root.querySelector('[data-skeleton]'),
        empty: root.querySelector('[data-empty]'),
        error: root.querySelector('[data-error]'),
        more: root.querySelector('[data-more]'),
        search: root.querySelector('[data-search]'),
        searchClear: root.querySelector('[data-search-clear]'),
    };
    // The fixed bulk bar lives outside #akdBugs, like the Blog and Help pages.
    const bar = document.querySelector('[data-bulkbar="reports"]');

    // ------------------------------------------------------------------ rows
    const checkboxHtml = (label, checked) => `
        <label class="akd-ann-check">
            <input type="checkbox" data-select-row ${checked ? 'checked' : ''} aria-label="${escapeHtml(label)}">
            <span class="akd-ann-check__box" aria-hidden="true">
                <i class="fa-solid fa-check"></i><i class="fa-solid fa-minus"></i>
            </span>
        </label>`;

    const iconButton = (action, icon, label, extraClass = '') => `
        <button type="button" class="akd-ann-iconbtn${extraClass}" data-action="${action}"
            aria-label="${escapeHtml(label)}" title="${escapeHtml(label)}">
            <i class="${icon}" aria-hidden="true"></i>
        </button>`;

    function reportRow(item) {
        const selected = state.selected.has(item.id);
        const excerpt = collapseSpaces(item.excerpt || '');
        const title = excerpt || `Report #${item.id}`;
        const sub = [item.reporter ? `@${item.reporter}` : 'Deleted account', item.page || '']
            .filter(Boolean).map(escapeHtml).join(' <span class="akd-bl-dot" aria-hidden="true">\u00b7</span> ');
        const reason = item.status === 'closed' && REASON_LABELS[item.close_reason]
            ? `<span class="akd-bl-cell__label">${escapeHtml(REASON_LABELS[item.close_reason])}</span>` : '';

        return `
            <li class="akd-bl-row${selected ? ' is-selected' : ''}${pendingDelete.has(item.id) ? ' is-pending' : ''}" data-id="${item.id}">
                ${checkboxHtml(`Select report ${item.id}`, selected)}
                <div class="akd-bl-row__main">
                    <span class="akd-bl-mark" aria-hidden="true"><i class="fa-solid fa-bug"></i></span>
                    <div class="akd-bl-row__text">
                        <div class="akd-bl-row__titleline">
                            <button type="button" class="akd-bl-row__title akd-br__rowtitle" data-action="open">${escapeHtml(title)}</button>
                        </div>
                        <p class="akd-bl-row__sub">${sub}</p>
                    </div>
                </div>
                <div class="akd-bl-row__meta">
                    <div class="akd-bl-cell">${statusPill(item.status)}${reason}</div>
                    <div class="akd-bl-cell akd-bl-cell--date">
                        <time datetime="${escapeHtml(item.created_at || '')}">${escapeHtml(formatDate(item.created_at))}</time>
                        <span class="akd-bl-cell__label">Reported</span>
                    </div>
                    <div class="akd-bl-cell">${item.images > 0 ? Number(item.images) : '<span class="akd-bl-muted">None</span>'}</div>
                </div>
                <div class="akd-bl-row__actions">
                    ${iconButton('open', 'fa-regular fa-eye', `Open report ${item.id}`)}
                    ${iconButton('delete', 'fa-regular fa-trash-can', `Delete report ${item.id}`, ' akd-ann-iconbtn--danger')}
                </div>
            </li>`;
    }

    // ------------------------------------------------------------------ rendering
    const total = () => Object.values(state.counts).reduce((sum, n) => sum + (n || 0), 0);
    const isFiltered = () => Boolean(state.filters.status || state.filters.q);

    function summary() {
        if (!isFiltered()) return plural(total(), 'report', 'reports');
        const n = state.items.length;
        return `${n}${state.has_more ? '+' : ''} ${n === 1 ? 'result' : 'results'}`;
    }

    function emptySpec() {
        if (state.filters.q) {
            return { icon: 'fa-magnifying-glass', title: 'No matching reports',
                text: 'Try a different search, or clear the filters.', label: 'Clear filters', action: 'clear-filters' };
        }

        const byStatus = {
            new: ['No new reports', 'Reports members send from the Help Centre show up here.'],
            investigating: ['Nothing under investigation', 'Reports you are working on appear here.'],
            resolved: ['Nothing resolved yet', 'Reports you mark as resolved appear here.'],
            closed: ['No closed reports', 'Closed reports appear here until you delete them.'],
        };

        const spec = byStatus[state.filters.status];

        return { icon: 'fa-bug', title: spec ? spec[0] : 'No bug reports yet',
            text: spec ? spec[1] : 'Reports members send from the Help Centre show up here.', label: '', action: '' };
    }

    function fillEmpty() {
        const spec = emptySpec();
        els.empty.querySelector('[data-empty-icon]').className = `fa-solid ${spec.icon}`;
        els.empty.querySelector('[data-empty-title]').textContent = spec.title;
        els.empty.querySelector('[data-empty-text]').textContent = spec.text;
        const button = els.empty.querySelector('[data-empty-action]');
        button.hidden = !spec.label;
        button.textContent = spec.label;
        button.dataset.action = spec.action;
    }

    function renderCounts() {
        root.querySelectorAll('[data-status-count]').forEach((el) => {
            const key = el.dataset.statusCount;
            el.textContent = String(key === 'all' ? total() : (state.counts[key] || 0));
        });

        root.querySelectorAll('[data-status-filter]').forEach((chip) => {
            const key = chip.dataset.statusFilter === 'all' ? '' : chip.dataset.statusFilter;
            chip.setAttribute('aria-pressed', String(key === state.filters.status));
        });
    }

    function updateSelection() {
        const count = state.selected.size;

        if (bar) {
            bar.classList.toggle('is-visible', count > 0);
            bar.querySelector('[data-bulk-count]').textContent = `${count} selected`;
        }

        root.classList.toggle('has-selection', count > 0);

        els.list.querySelectorAll('[data-id]').forEach((row) => {
            const on = state.selected.has(Number(row.dataset.id));
            row.classList.toggle('is-selected', on);
            const box = row.querySelector('[data-select-row]');
            if (box) box.checked = on;
        });

        const chosen = state.items.filter((item) => state.selected.has(item.id)).length;
        els.selectAll.checked = state.items.length > 0 && chosen === state.items.length;
        els.selectAll.indeterminate = chosen > 0 && chosen < state.items.length;
    }

    function render() {
        const hasItems = state.items.length > 0;

        els.list.innerHTML = state.items.map(reportRow).join('');
        els.list.classList.toggle('is-loading', state.loading && hasItems);
        els.skeleton.hidden = !(state.loading && !hasItems);
        els.head.hidden = !hasItems;
        els.error.hidden = !(state.error && !hasItems && !state.loading);

        const showEmpty = !hasItems && !state.error && !state.loading && state.loaded;
        els.empty.hidden = !showEmpty;
        if (showEmpty) fillEmpty();

        els.more.hidden = !state.has_more;
        els.summary.textContent = summary();
        renderCounts();
        updateSelection();
    }

    function pruneSelection() {
        const ids = new Set(state.items.map((item) => item.id));
        state.selected.forEach((id) => { if (!ids.has(id)) state.selected.delete(id); });
    }

    // ------------------------------------------------------------------ data
    function listUrl(page) {
        const params = new URLSearchParams();
        if (state.filters.status) params.set('status', state.filters.status);
        if (state.filters.q) params.set('q', state.filters.q);
        params.set('page', String(page));

        return `${API}?${params}`;
    }

    async function fetchReports({ append = false } = {}) {
        const token = ++state.seq;
        const page = append ? state.page + 1 : 1;
        state.loading = true;
        state.error = false;
        render();

        try {
            const result = await api(listUrl(page));
            if (token !== state.seq) return;
            if (result.success === false) throw new Error('Request failed');

            const incoming = result.items || [];

            if (append) {
                const known = new Set(state.items.map((item) => item.id));
                state.items = state.items.concat(incoming.filter((item) => !known.has(item.id)));
            } else {
                state.items = incoming;
            }

            state.page = result.page ?? page;
            state.has_more = Boolean(result.has_more);
            state.loaded = true;
            if (result.counts) state.counts = result.counts;
            pruneSelection();
        } catch (err) {
            if (token !== state.seq) return;
            state.error = true;
            if (state.items.length) handleApiError(err, 'Could not refresh the list.');
        } finally {
            if (token === state.seq) {
                state.loading = false;
                render();
            }
        }
    }

    // ------------------------------------------------------------------ delete
    async function deleteReports(ids) {
        ids = ids.filter((id) => !pendingDelete.has(id));
        if (!ids.length || state.busy) return;

        const single = ids.length === 1;
        const confirmed = await confirmDialog.ask({
            title: single ? 'Delete this report permanently?' : `Delete ${ids.length} reports permanently?`,
            message: `${single ? 'This report' : `These ${ids.length} reports`} will be erased with ${single ? 'its' : 'their'} screenshots and technical details. This can't be undone.`,
            confirmLabel: single ? 'Delete forever' : `Delete ${ids.length} forever`,
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed) return;

        return performDelete(ids);
    }

    /** Runs the request for already confirmed ids. Returns true when at least one report was deleted. */
    async function performDelete(ids) {
        const setPending = (on) => ids.forEach((id) => {
            if (on) pendingDelete.add(id); else pendingDelete.delete(id);
            const row = els.list.querySelector(`[data-id="${id}"]`);
            row?.classList.toggle('is-pending', on);
            row?.setAttribute('aria-busy', String(on));
        });

        state.busy = true;
        setPending(true);

        try {
            const result = await api(API, { method: 'DELETE', body: { ids } });

            if (result.success === false) {
                notifyError(result.message || 'Could not delete the reports.');
                return false;
            }

            ids.forEach((id) => state.selected.delete(id));
            const deleted = Number(result.deleted) || 0;
            const failed = Number(result.failed) || 0;

            if (failed > 0) {
                warning(`${plural(deleted, 'report', 'reports')} deleted. ${plural(failed, 'report', 'reports')} could not be deleted. Try again.`);
            } else {
                success(`${plural(deleted, 'report', 'reports')} deleted.`);
            }

            return deleted > 0;
        } catch (err) {
            handleApiError(err, 'Could not delete the reports.');
            return false;
        } finally {
            setPending(false);
            state.busy = false;
            fetchReports();
        }
    }

    // ------------------------------------------------------------------ detail modal
    async function openDetail(id) {
        if (modal.isOpen() || state.busy) return;

        try {
            const res = await api(`${API}/${id}`);

            if (res.success === false) {
                notifyError(res.message || 'Could not open the report.');
                return;
            }

            mountDetail(res.report);
        } catch (err) {
            handleApiError(err, 'Could not open the report.');
        }
    }

    function mountDetail(initial) {
        let report = initial;
        let working = false;
        let chosenStatus = report.status;
        const toggle = (el, show) => { el.hidden = !show; el.style.display = show ? '' : 'none'; };
        const body = document.createElement('div');
        body.className = 'akd-br';
        body.innerHTML = DETAIL_TEMPLATE;
        const $ = (selector) => body.querySelector(selector);
        const summaryEl = $('[data-summary]');
        const fields = { status: $('[data-field="status"]'), close_reason: $('[data-field="close_reason"]') };
        const reasonField = $('[data-reason-field]');
        const applyBtn = $('[data-apply]');
        const reopenBtn = $('[data-reopen]');
        const timeline = $('[data-timeline]');
        const retention = $('[data-retention]');
        const diag = $('[data-diag]');

        const statusSelect = initSelect($('[data-status-select]'), {
            options: Object.entries(STATUS_LABELS).map(([value, label]) => ({ value, label })),
            value: report.status,
            title: 'Status',
            onChange: (value) => { chosenStatus = value; clearFieldError(fields.status); syncControls(); },
        });

        const reasonSelect = initSelect($('[data-reason-select]'), {
            options: Object.entries(REASON_LABELS).map(([value, label]) => ({ value, label })),
            value: report.close_reason || '',
            placeholder: 'Choose a reason',
            title: 'Close reason',
            onChange: () => { clearFieldError(fields.close_reason); syncControls(); },
        });

        // Member-written text only ever goes through textContent.
        $('[data-description]').textContent = report.description;

        if (report.page) {
            $('[data-page]').textContent = report.page;
            $('[data-page-line]').hidden = false;
        }

        const shots = $('[data-shots]');

        report.attachments.forEach((file, index) => {
            const li = document.createElement('li');
            li.className = 'akd-br__shot';
            const link = document.createElement('a');
            link.href = file.url;
            link.dataset.fancybox = `report-${report.id}`;
            link.dataset.caption = `Screenshot ${index + 1} of ${report.attachments.length}`;
            link.setAttribute('aria-label', `View screenshot ${index + 1} full size`);
            const img = document.createElement('img');
            img.src = file.url;
            img.alt = `Screenshot ${index + 1}`;
            img.loading = 'lazy';
            const caption = document.createElement('span');
            caption.textContent = `${file.width} x ${file.height}, ${formatSize(file.size_bytes)}`;
            link.append(img);
            li.append(link, caption);
            shots.appendChild(li);
        });

        $('[data-shots-section]').hidden = report.attachments.length === 0;

        const changed = () => {
            const status = chosenStatus;
            if (status !== report.status) return true;
            return status === 'closed' && reasonSelect.getValue() !== (report.close_reason || '');
        };

        function syncControls() {
            toggle(reasonField, chosenStatus === 'closed');
            applyBtn.disabled = working || !changed();
            toggle(reopenBtn, ['closed', 'resolved'].includes(report.status));
            reopenBtn.disabled = working;
            deleteBtn.disabled = working;
        }

        function diagnostics() {
            const d = report.diagnostics;
            const join = (...parts) => parts.filter((p) => p !== null && p !== '').join(' ');
            const rows = [
                ['IP address', d.ip_address],
                ['Device', join(d.brand, d.model, d.device_type ? `(${d.device_type})` : '')],
                ['System', join(d.os, d.os_version)],
                ['Browser', join(d.browser, d.browser_version)],
                ['Viewport', d.viewport_width && d.viewport_height ? `${d.viewport_width} x ${d.viewport_height}` : ''],
                ['Screen', d.screen_width && d.screen_height
                    ? `${d.screen_width} x ${d.screen_height}${d.pixel_ratio ? ` at ${d.pixel_ratio}x` : ''}` : ''],
                ['Touch points', d.touch_points],
                ['Language', d.language],
                ['Time zone', d.timezone],
                ['Bot', d.is_bot ? 'Yes' : ''],
                ['User agent', d.user_agent],
            ].filter(([, value]) => value !== null && value !== undefined && value !== '');

            diag.replaceChildren();

            if (!rows.length) {
                const dd = document.createElement('dd');
                dd.textContent = 'No technical details are stored for this report.';
                diag.appendChild(dd);
                return;
            }

            rows.forEach(([label, value]) => {
                const dt = document.createElement('dt');
                dt.textContent = label;
                const dd = document.createElement('dd');
                dd.textContent = String(value);
                diag.append(dt, dd);
            });
        }

        function paint() {
            const reporter = report.reporter ? `@${report.reporter}` : 'Deleted account';
            const reason = report.status === 'closed' && REASON_LABELS[report.close_reason]
                ? ` <span class="akd-bl-muted">${escapeHtml(REASON_LABELS[report.close_reason])}</span>` : '';

            summaryEl.innerHTML = `${statusPill(report.status)}${reason}
                <span class="akd-bl-dot" aria-hidden="true">\u00b7</span><span>${escapeHtml(reporter)}</span>
                <span class="akd-bl-dot" aria-hidden="true">\u00b7</span><span>${escapeHtml(formatDateTime(report.created_at))}</span>`;

            const steps = [['Reported', report.created_at], ['Investigating since', report.investigating_at],
                ['Resolved', report.resolved_at], ['Closed', report.closed_at]].filter(([, iso]) => iso);

            timeline.innerHTML = steps.map(([label, iso]) => `
                <li><span>${escapeHtml(label)}</span><time datetime="${escapeHtml(iso)}">${escapeHtml(formatDateTime(iso))}</time></li>`).join('');

            if (report.diagnostics_cleared) {
                retention.textContent = 'Technical details and screenshots have been removed from this report.';
            } else if (report.status === 'closed' && report.purge_at) {
                const due = parseIso(report.purge_at);
                retention.textContent = due && due.getTime() > Date.now()
                    ? `Technical details and screenshots are removed automatically on ${formatDate(report.purge_at)}.`
                    : `The retention period ended on ${formatDate(report.purge_at)}. Technical details and screenshots are due for removal.`;
            } else {
                retention.textContent = 'Technical details and screenshots are removed automatically 90 days after the report is closed.';
            }

            diagnostics();
            chosenStatus = report.status;
            statusSelect.setValue(report.status);
            reasonSelect.setValue(report.close_reason || '');
            syncControls();
        }

        function showErrors(res) {
            const unmatched = [];

            Object.entries(res.errors || {}).forEach(([key, message]) => {
                if (fields[key]) setFieldError(fields[key], message);
                else unmatched.push(message);
            });

            if (!res.errors) unmatched.push(res.message || 'Could not change the status.');
            if (unmatched.length) notifyError(unmatched[0]);
        }

        async function changeStatus(status, reason, button, doneMessage) {
            if (working) return;
            clearFieldError(fields.status);
            clearFieldError(fields.close_reason);

            if (status === 'closed' && !reason) {
                setFieldError(fields.close_reason, 'Choose why this report is being closed.');
                return;
            }

            working = true;
            syncControls();
            setLoading(button, 'Saving...');

            try {
                const res = await api(`${API}/${report.id}/status`, {
                    method: 'POST', body: { status, close_reason: status === 'closed' ? reason : null },
                });

                if (res.success === false) {
                    showErrors(res);
                    return;
                }

                report = res.report;
                success(doneMessage);
                fetchReports();
            } catch (err) {
                handleApiError(err, 'Could not change the status.');
            } finally {
                working = false;
                if (button.isConnected) clearLoading(button);
                paint();
            }
        }

        applyBtn.addEventListener('click', () => changeStatus(chosenStatus, reasonSelect.getValue(),
        applyBtn, 'Status updated.'));
        reopenBtn.addEventListener('click', () => changeStatus('investigating', '', reopenBtn, 'Report reopened.'));

        // ---- footer
        const deleteBtn = document.createElement('button');
        deleteBtn.type = 'button';
        deleteBtn.className = 'akd-admin-btn akd-admin-btn--danger';
        deleteBtn.textContent = 'Delete report';

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'akd-admin-btn';
        closeBtn.textContent = 'Close';
        closeBtn.addEventListener('click', () => modal.close());

        const footer = document.createDocumentFragment();
        footer.append(deleteBtn, closeBtn);

        deleteBtn.addEventListener('click', async () => {
            if (working || state.busy) return;

            const confirmed = await confirmDialog.ask({
                title: 'Delete this report permanently?',
                message: `Report #${report.id} will be erased with its screenshots and technical details. This can't be undone.`,
                confirmLabel: 'Delete forever',
                cancelLabel: 'Cancel',
                destructive: true,
            });

            if (!confirmed) return;

            working = true;
            syncControls();
            const deleted = await performDelete([report.id]);
            working = false;

            if (deleted) {
                await modal.close();
            } else {
                syncControls();
            }
        });

        paint();

        modal.open({
            title: `Report #${report.id}`,
            subtitle: 'Sent by a member from the Help Centre.',
            content: body,
            footer,
            size: 'default',
            className: 'akd-bl-modal akd-br-modal',
            beforeClose: async () => !working,
        });
    }

    // ------------------------------------------------------------------ search, filters, selection
    let searchTimer = 0;

    els.search.addEventListener('input', () => {
        const value = collapseSpaces(els.search.value);
        els.searchClear.hidden = value === '';
        clearTimeout(searchTimer);

        searchTimer = setTimeout(() => {
            if (state.filters.q === value) return;
            state.filters.q = value;
            fetchReports();
        }, SEARCH_DEBOUNCE_MS);
    });

    els.search.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        clearTimeout(searchTimer);
        state.filters.q = collapseSpaces(els.search.value);
        fetchReports();
    });

    function clearFilters() {
        state.filters = { status: '', q: '' };
        els.search.value = '';
        els.searchClear.hidden = true;
        fetchReports();
    }

    root.addEventListener('change', (event) => {
        const target = event.target;

        if (target instanceof HTMLInputElement && target.hasAttribute('data-select-all')) {
            state.items.forEach((item) => (target.checked ? state.selected.add(item.id) : state.selected.delete(item.id)));
            state.last = null;
            updateSelection();
        }
    });

    root.addEventListener('click', (event) => {
        const checkbox = event.target.closest('input[data-select-row]');

        if (checkbox) {
            const id = Number(checkbox.closest('[data-id]')?.dataset.id);

            if (event.shiftKey && state.last !== null && state.last !== id) {
                const a = state.items.findIndex((item) => item.id === id);
                const b = state.items.findIndex((item) => item.id === state.last);

                if (a !== -1 && b !== -1) {
                    const [start, end] = [a, b].sort((x, y) => x - y);
                    state.items.slice(start, end + 1).forEach((item) => state.selected.add(item.id));
                }
            } else if (checkbox.checked) {
                state.selected.add(id);
            } else {
                state.selected.delete(id);
            }

            state.last = id;
            updateSelection();
            return;
        }

        const chip = event.target.closest('[data-status-filter]');

        if (chip) {
            const next = chip.dataset.statusFilter === 'all' ? '' : chip.dataset.statusFilter;
            if (state.filters.status === next) return;
            state.filters.status = next;
            fetchReports();
            return;
        }

        if (event.target.closest('[data-search-clear]')) {
            els.search.value = '';
            els.searchClear.hidden = true;
            state.filters.q = '';
            els.search.focus();
            fetchReports();
            return;
        }

        const trigger = event.target.closest('[data-action], [data-empty-action]');
        if (!trigger || !root.contains(trigger)) return;

        const rowId = Number(trigger.closest('[data-id]')?.dataset.id) || null;

        switch (trigger.dataset.action) {
            case 'open':
                if (rowId) openDetail(rowId);
                break;

            case 'delete':
                if (rowId) deleteReports([rowId]);
                break;

            case 'load-more':
                setLoading(trigger, 'Loading...');
                fetchReports({ append: true }).finally(() => clearLoading(trigger));
                break;

            case 'retry':
                fetchReports();
                break;

            case 'clear-filters':
                clearFilters();
                break;

            default:
                break;
        }
    });

    bar?.addEventListener('click', (event) => {
        const button = event.target.closest('[data-bulk-action]');
        if (!button) return;

        if (button.dataset.bulkAction === 'clear') {
            state.selected.clear();
            state.last = null;
            updateSelection();
        } else {
            deleteReports(Array.from(state.selected));
        }
    });

    // ------------------------------------------------------------------ initial render
    render();

    if (boot.openId) {
        history.replaceState(null, '', location.pathname);
        openDetail(boot.openId);
    }
}