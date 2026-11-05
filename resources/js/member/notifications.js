import { useConfirmDialog } from '../modules/confirm-dialog';
import { api, handleApiError } from '../modules/api';
import { success } from '../modules/toast';
import { optimistic, createSerialQueue } from '../modules/optimistic';
import { applyNotifCount } from './announcement-unread';

const API = '/member/api/notifications';
const DESKTOP_QUERY = '(min-width: 1024px)';
const FILTER_SCROLL_STEP = 160;
const OVERFLOW_TOLERANCE = 2;
const BULK_CHUNK = 100;            // the API accepts at most 100 ids per request
const REMOVE_MS = 260;             // matches the .is-removing transition
const DROPDOWN_REFRESH_MS = 10000; // do not refetch the dropdown more often than this

function prefersReducedMotion() {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/** Same wording as NotificationService's RelativeTime::ago() on the server. */
function relativeTime(ts) {
    const diff = Math.max(0, Math.floor(Date.now() / 1000 - ts));
    if (diff < 60) return 'Just now';
    if (diff < 3600) return `${Math.floor(diff / 60)}m ago`;
    if (diff < 86400) return `${Math.floor(diff / 3600)}h ago`;

    const startOfDay = (date) => new Date(date.getFullYear(), date.getMonth(), date.getDate());
    const then = new Date(ts * 1000);
    const now = new Date();
    const days = Math.round((startOfDay(now) - startOfDay(then)) / 86400000);

    if (days <= 1) return 'Yesterday';
    if (days < 7) return `${days} days ago`;

    return then.toLocaleDateString('en-US', then.getFullYear() === now.getFullYear()
        ? { month: 'short', day: 'numeric' }
        : { month: 'short', day: 'numeric', year: 'numeric' });
}

/* ============================================================
 * Desktop notification dropdown (header bell)
 * ============================================================ */
let dropdownInitialized = false;

function renderDropdownItems(dropdown, html) {
    let list = dropdown.querySelector('.akd-notif-dropdown__list');
    let empty = dropdown.querySelector('.akd-notif-dropdown__empty');
    const header = dropdown.querySelector('.akd-notif-dropdown__header');

    if (!html.trim()) {
        list?.remove();

        if (!empty) {
            empty = document.createElement('div');
            empty.className = 'akd-notif-dropdown__empty';
            empty.innerHTML = "<p>No notifications yet</p><span>We'll show your latest activity here.</span>";
            header?.after(empty);
        }

        return;
    }

    empty?.remove();

    if (!list) {
        list = document.createElement('ul');
        list.className = 'akd-notif-dropdown__list';
        header?.after(list);
    }

    list.innerHTML = html; // server-rendered and escaped (dropdown-item.php)
}

export function initNotificationDropdown() {
    if (dropdownInitialized) return; // guards against accidental double init

    const root = document.querySelector('[data-notif-root]');
    const trigger = document.querySelector('[data-notif-trigger]');
    const dropdown = document.querySelector('[data-notif-dropdown]');

    if (!root || !trigger || !dropdown) {
        return;
    }

    dropdownInitialized = true;

    const desktopQuery = window.matchMedia(DESKTOP_QUERY);
    let isOpen = false;
    let lastFetch = 0;
    let fetching = false;

    // The badge is live, so the list must not be older than it. Refreshed when the
    // dropdown opens (and while it is open if the count changes). This only READS:
    // the dropdown never marks anything read.
    async function refresh() {
        if (fetching || Date.now() - lastFetch < DROPDOWN_REFRESH_MS) return;
        fetching = true;

        try {
            const result = await api(`${API}/recent`);
            if (result.success === false) return;

            applyNotifCount(result.unread, result.at);
            renderDropdownItems(dropdown, result.html || '');
            lastFetch = Date.now();
        } catch {
            // keep what the page rendered
        } finally {
            fetching = false;
        }
    }

    function close({ returnFocus = false } = {}) {
        if (!isOpen) return;
        isOpen = false;
        dropdown.classList.remove('is-open');
        trigger.setAttribute('aria-expanded', 'false');
        if (returnFocus) trigger.focus();
    }

    function open() {
        if (isOpen) return;
        isOpen = true;
        dropdown.classList.add('is-open');
        trigger.setAttribute('aria-expanded', 'true');
        refresh();
    }

    document.addEventListener('akd:notif-count', () => {
        lastFetch = 0;
        if (isOpen) refresh();
    });

    document.addEventListener('akd:notifs-changed', () => { lastFetch = 0; });

    trigger.addEventListener('click', () => {
        if (!desktopQuery.matches) {
            window.location.assign('/member/notifications');
            return;
        }

        isOpen ? close() : open();
    });

    document.addEventListener('click', (event) => {
        if (isOpen && !root.contains(event.target)) close();
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && isOpen) close({ returnFocus: true });
    });

    desktopQuery.addEventListener('change', (event) => {
        if (!event.matches) close();
    });
}

/* ============================================================
 * Full Notifications page
 * ============================================================ */
function updateEdgeClasses(rows) {
    let first = null;
    let last = null;

    rows.forEach((row) => {
        row.classList.remove('is-first-visible', 'is-last-visible');
        if (row.hidden) return;
        if (!first) first = row;
        last = row;
    });

    if (first) first.classList.add('is-first-visible');
    if (last) last.classList.add('is-last-visible');
}

function parseRows(html) {
    const template = document.createElement('template');
    template.innerHTML = html || '';

    return Array.from(template.content.children).filter((el) => el.matches('[data-notify-row]'));
}

// Owns the selected-id set and keeps the bulk bar / Select all control in sync with
// it. Rows are read from the DOM on every refresh, so rows that were loaded, inserted
// live or removed can never disagree with the selection.
function createSelectionController(getRows) {
    const bulkBar = document.querySelector('[data-notify-bulkbar]');
    const bulkCount = document.querySelector('[data-notify-bulk-count]');
    const selectAllBtn = document.querySelector('[data-notify-select-all]');
    const selectAllLabel = selectAllBtn?.querySelector('[data-notify-select-all-label]');
    const selected = new Set();

    function refresh() {
        const rows = getRows();
        const present = new Set(rows.map((row) => row.dataset.notifyId));
        selected.forEach((id) => { if (!present.has(id)) selected.delete(id); });

        rows.forEach((row) => {
            const on = selected.has(row.dataset.notifyId);
            row.classList.toggle('is-selected', on);
            row.querySelector('[data-notify-select]')?.setAttribute('aria-pressed', String(on));
        });

        const count = selected.size;
        if (bulkBar) bulkBar.classList.toggle('is-visible', count > 0);
        if (bulkCount) bulkCount.textContent = `${count} selected`;

        if (selectAllBtn) {
            const allSelected = rows.length > 0 && rows.every((row) => selected.has(row.dataset.notifyId));

            selectAllBtn.hidden = rows.length === 0;
            selectAllBtn.setAttribute('aria-pressed', String(allSelected));

            if (selectAllLabel) {
                selectAllLabel.textContent = allSelected ? 'Clear selection' : 'Select all';
            }
        }
    }

    return { selected, refresh };
}

function initNotifyFilter(onSelect) {
    const root = document.querySelector('[data-notify-filter]');
    if (!root) return;
    const buttons = Array.from(root.querySelectorAll('[data-filter-value]'));

    buttons.forEach((button) => {
        button.addEventListener('click', () => {
            if (button.getAttribute('aria-pressed') === 'true') return;
            buttons.forEach((btn) => btn.setAttribute('aria-pressed', String(btn === button)));
            onSelect(button.dataset.filterValue, button.textContent.trim());
        });
    });
}

function initNotifyFilterOverflowNav() {
    const root = document.querySelector('[data-notify-filter]');
    if (!root) return;
    const scroller = root.querySelector('[data-filter-scroll]');
    const prevBtn = root.querySelector('[data-filter-nav="prev"]');
    const nextBtn = root.querySelector('[data-filter-nav="next"]');
    if (!scroller || !prevBtn || !nextBtn) return;

    function updateNavState() {
        const hasOverflow = scroller.scrollWidth > scroller.clientWidth + OVERFLOW_TOLERANCE;
        prevBtn.hidden = !hasOverflow;
        nextBtn.hidden = !hasOverflow;
        if (!hasOverflow) return;
        prevBtn.disabled = scroller.scrollLeft <= OVERFLOW_TOLERANCE;
        nextBtn.disabled = scroller.scrollLeft >= scroller.scrollWidth - scroller.clientWidth - OVERFLOW_TOLERANCE;
    }

    prevBtn.addEventListener('click', () => scroller.scrollBy({ left: -FILTER_SCROLL_STEP, behavior: 'smooth' }));
    nextBtn.addEventListener('click', () => scroller.scrollBy({ left: FILTER_SCROLL_STEP, behavior: 'smooth' }));
    scroller.addEventListener('scroll', updateNavState, { passive: true });
    let resizeTimer;

    window.addEventListener('resize', () => {
        window.clearTimeout(resizeTimer);
        resizeTimer = window.setTimeout(updateNavState, 150);
    });

    updateNavState();
}

export function initNotificationsPage() {
    const page = document.querySelector('[data-notify-page]');
    if (!page) return;

    const group = page.querySelector('[data-notify-group]');
    const emptyState = page.querySelector('[data-notify-empty]');
    const moreWrap = page.querySelector('[data-notify-more]');
    const moreBtn = page.querySelector('[data-notify-load-more]');
    const loadingEl = page.querySelector('[data-notify-loading]');
    const errorEl = page.querySelector('[data-notify-error]');
    const retryBtn = page.querySelector('[data-notify-retry]');
    const status = document.querySelector('[data-notify-status]');
    const filterRoot = document.querySelector('[data-notify-filter]');
    if (!group) return;

    const confirmDialog = useConfirmDialog();
    const queue = createSerialQueue();

    const state = {
        filter: 'all',
        hasMore: page.dataset.hasMore === '1',
        nextCursor: page.dataset.nextCursor || null,
        loadError: page.dataset.loadError === '1', // the page-open itself failed: Try again reloads
        error: page.dataset.loadError === '1',
        seq: 0,                                    // bumped by every filter change; stale responses are ignored
        filtering: false,
        loadingMore: false,
        removed: new Set(),                        // ids deleted in this session: never re-inserted
    };

    const rowsOf = () => Array.from(group.querySelectorAll('[data-notify-row]:not(.is-removing)'));
    const rowId = (row) => row.dataset.notifyId;
    const announce = (message) => { if (status) status.textContent = message; };
    const selection = createSelectionController(rowsOf);

    function syncView() {
        const rows = rowsOf();
        const hasRows = rows.length > 0;

        updateEdgeClasses(rows);
        group.hidden = !hasRows;
        group.classList.toggle('is-loading', state.filtering);
        if (emptyState) emptyState.hidden = hasRows || state.error || state.filtering;
        if (errorEl) errorEl.hidden = !state.error;
        if (loadingEl) loadingEl.hidden = !state.filtering;
        if (moreWrap) moreWrap.hidden = !(state.hasMore && !state.error && !state.filtering && hasRows);
    }

    function refreshAll() {
        syncView();
        selection.refresh();
    }

    // ---- Server reads -----------------------------------------------------
    async function fetchBatch({ type, cursor } = {}) {
        const params = new URLSearchParams();
        if (type && type !== 'all') params.set('type', type);
        if (cursor) params.set('cursor', cursor);
        const query = params.toString();

        const result = await api(query ? `${API}?${query}` : API);
        if (result.success === false) throw new Error(result.message || 'Could not load notifications.');

        return result;
    }

    const activeLabel = () => filterRoot?.querySelector('[aria-pressed="true"]')?.textContent.trim() || 'All';

    async function loadFilter(value, label) {
        state.filter = value;
        const token = ++state.seq;
        state.filtering = true;
        state.error = false;
        state.loadingMore = false;
        selection.selected.clear();
        refreshAll();

        try {
            const result = await fetchBatch({ type: value });
            if (token !== state.seq) return;

            const rows = parseRows(result.html);
            group.replaceChildren(...rows.filter((row) => !state.removed.has(rowId(row))));
            state.hasMore = Boolean(result.has_more);
            state.nextCursor = result.next_cursor || null;

            announce(rows.length === 0
                ? `No notifications in ${label}.`
                : `Showing ${rows.length} notification${rows.length === 1 ? '' : 's'} in ${label}.`);
        } catch (err) {
            if (token !== state.seq) return;
            group.replaceChildren();
            state.hasMore = false;
            state.error = true;
            announce(`Could not load notifications in ${label}.`);
        } finally {
            if (token === state.seq) {
                state.filtering = false;
                refreshAll();
            }
        }
    }

    async function loadMore() {
        if (state.loadingMore || state.filtering || !state.hasMore || !state.nextCursor) return;

        const token = state.seq;
        state.loadingMore = true;
        if (moreBtn) {
            moreBtn.disabled = true;
            moreBtn.textContent = 'Loading…';
        }

        try {
            const result = await fetchBatch({ type: state.filter, cursor: state.nextCursor });
            if (token !== state.seq) return;

            parseRows(result.html).forEach((row) => {
                const id = rowId(row);
                if (state.removed.has(id) || group.querySelector(`[data-notify-id="${CSS.escape(id)}"]`)) return;
                group.append(row);
            });

            state.hasMore = Boolean(result.has_more);
            state.nextCursor = result.next_cursor || null;
        } catch (err) {
            if (token === state.seq) handleApiError(err, 'Could not load more notifications.');
        } finally {
            state.loadingMore = false;

            if (moreBtn) {
                moreBtn.disabled = false;
                moreBtn.textContent = 'Load more';
            }

            if (token === state.seq) refreshAll();
        }
    }

    // ---- Deleting (optimistic, rolled back on failure) ----------------------
    function detachRows(rows) {
        const reduce = prefersReducedMotion();

        return rows.map((row) => {
            const entry = { row, id: rowId(row), timer: null };

            state.removed.add(entry.id);
            selection.selected.delete(entry.id);
            document.querySelector(`[data-notif-dropdown] [data-notif-id="${CSS.escape(entry.id)}"]`)?.remove();

            if (reduce) {
                row.remove();
            } else {
                row.classList.add('is-removing');
                entry.timer = window.setTimeout(() => row.remove(), REMOVE_MS);
            }

            return entry;
        });
    }

    // Puts rows back exactly where they were, even when neighbours were removed too.
    function restoreRows(entries, order) {
        const restoring = new Set(entries.map((entry) => entry.row));

        entries.forEach((entry) => {
            window.clearTimeout(entry.timer);
            entry.row.classList.remove('is-removing');
            state.removed.delete(entry.id);
        });

        order.forEach((node, index) => {
            if (!restoring.has(node) || node.isConnected) return;

            const ref = order.slice(index + 1).find((next) => next.parentNode === group) || null;
            group.insertBefore(node, ref);
        });

        document.dispatchEvent(new CustomEvent('akd:notifs-changed')); // the dropdown list is now stale
        refreshAll();
    }

    function afterRemove() {
        refreshAll();

        // Deleted everything that was loaded but more exist: bring in the next batch.
        if (rowsOf().length === 0 && state.hasMore) loadMore();
    }

    async function deleteOne(row) {
        const title = row.querySelector('.akd-notify-row__title')?.textContent?.trim() || 'this notification';

        const confirmed = await confirmDialog.ask({
            title: 'Delete notification',
            message: `Delete "${title}"? This can't be undone.`,
            confirmLabel: 'Delete',
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed || !row.isConnected) return;

        const id = rowId(row);
        let snap = null;

        optimistic({
            apply: () => {
                const order = rowsOf();
                snap = { order, entries: detachRows([row]) };
                afterRemove();
                return snap;
            },
            request: () => api(`${API}/${encodeURIComponent(id)}`, { method: 'DELETE' }),
            commit: (result) => applyNotifCount(result.unread, result.at),
            rollback: () => restoreRows(snap.entries, snap.order),
            errorMessage: 'Could not delete the notification.',
            queue,
        });
    }

    async function deleteSelected() {
        const ids = new Set(selection.selected);
        const count = ids.size;
        if (count === 0) return;

        const confirmed = await confirmDialog.ask({
            title: 'Delete notifications',
            message: `Delete ${count} selected notification${count === 1 ? '' : 's'}? This can't be undone.`,
            confirmLabel: 'Delete',
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed) return;

        const rows = rowsOf().filter((row) => ids.has(rowId(row)));
        if (rows.length === 0) return;

        let snap = null;

        optimistic({
            apply: () => {
                const order = rowsOf();
                snap = { order, entries: detachRows(rows) };
                afterRemove();
                return snap;
            },
            // Chunks of 100, in order. Settled chunks leave snap.entries, so a failure
            // part-way restores only the rows that were not actually deleted.
            request: async () => {
                let last = null;

                for (let i = 0; i < rows.length; i += BULK_CHUNK) {
                    const chunk = rows.slice(i, i + BULK_CHUNK).map(rowId);
                    last = await api(API, { method: 'DELETE', body: { ids: chunk } });
                    if (last.success === false) return last;

                    snap.entries = snap.entries.filter((entry) => !chunk.includes(entry.id));
                    applyNotifCount(last.unread, last.at);
                }

                return last;
            },
            commit: () => success(`${rows.length} notification${rows.length === 1 ? '' : 's'} deleted.`),
            rollback: () => restoreRows(snap.entries, snap.order),
            errorMessage: 'Could not delete the notifications.',
            queue,
        });
    }

    // ---- Live rows (SSE) --------------------------------------------------
    // A row delivered while this page is open is inserted EXACTLY as the server rendered it:
    // unread. Nothing here marks anything read; only opening the page does that.
    document.addEventListener('akd:notif-new', (event) => {
        const { id, html } = event.detail || {};
        const key = String(id ?? '');

        if (!key || state.removed.has(key) || group.querySelector(`[data-notify-id="${CSS.escape(key)}"]`)) return;

        const row = parseRows(html)[0];
        if (!row) return;

        // Another category is open: the server returns this row when that category is opened.
        if (state.filter !== 'all' && row.dataset.notifyRow !== state.filter) return;

        row.classList.add('is-entering');
        group.prepend(row);
        refreshAll();

        requestAnimationFrame(() => {
            requestAnimationFrame(() => row.classList.remove('is-entering'));
        });

        announce(`New notification: ${row.querySelector('.akd-notify-row__title')?.textContent?.trim() || ''}`);
        document.dispatchEvent(new CustomEvent('akd:notifs-changed'));
    });

    // The clock tick only re-renders the relative times already on the page.
    document.addEventListener('akd:clock', () => {
        group.querySelectorAll('.akd-notify-row__time[data-ts]').forEach((el) => {
            const ts = Number(el.dataset.ts);
            if (!ts) return;
            const next = relativeTime(ts);
            if (el.textContent !== next) el.textContent = next;
        });
    });

    // ---- Wiring -----------------------------------------------------------
    group.addEventListener('click', (event) => {
        const selectBtn = event.target.closest('[data-notify-select]');

        if (selectBtn) {
            const row = selectBtn.closest('[data-notify-row]');
            const id = row && rowId(row);
            if (!id) return;

            selection.selected.has(id) ? selection.selected.delete(id) : selection.selected.add(id);
            selection.refresh();
            return;
        }

        const deleteBtn = event.target.closest('[data-notify-delete]');
        if (deleteBtn) deleteOne(deleteBtn.closest('[data-notify-row]'));
    });

    document.querySelector('[data-notify-clear-selection]')?.addEventListener('click', () => {
        selection.selected.clear();
        selection.refresh();
    });

    document.querySelector('[data-notify-select-all]')?.addEventListener('click', () => {
        const rows = rowsOf();
        const allSelected = rows.length > 0 && rows.every((row) => selection.selected.has(rowId(row)));

        rows.forEach((row) => {
            allSelected ? selection.selected.delete(rowId(row)) : selection.selected.add(rowId(row));
        });

        selection.refresh();
    });

    document.querySelector('[data-notify-bulk-delete]')?.addEventListener('click', deleteSelected);
    moreBtn?.addEventListener('click', loadMore);

    retryBtn?.addEventListener('click', () => {
        // The page-open itself failed (so nothing was marked read): redo it from the top.
        if (state.loadError) {
            window.location.reload();
            return;
        }

        loadFilter(state.filter, activeLabel());
    });

    initNotifyFilter(loadFilter);
    initNotifyFilterOverflowNav();
    refreshAll();
}