// resources/js/admin/notifications.js
// Admin notifications: header bell (live count + dropdown), the full /admin/notifications
// page (filter, load more, optimistic delete, live rows), and the one SSE connection.
//
// Connection model (same as the member side, no duplicate connections):
//  - the full page runs its own connection with ?after=<boundary>, so it also receives rows
//  - every other admin page shares ONE connection per browser (Web Locks leader election +
//    BroadcastChannel), which carries the unread count only

import { api, handleApiError } from '../modules/api';
import { success } from '../modules/toast';
import { optimistic, createSerialQueue } from '../modules/optimistic';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { openStream } from '../modules/event-stream';

const API = '/admin/api/notifications';
const STREAM_URL = '/admin/stream/events';
const BULK_CHUNK = 100;           // the API accepts at most 100 ids per request
const REMOVE_MS = 260;            // matches the .is-removing transition
const LIST_REFRESH_MS = 10000;    // do not refetch the dropdown more often than this
const TIME_REFRESH_MS = 60000;    // relative times on the page re-render this often

const prefersReducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/** Same wording as RelativeTime::ago() on the server. */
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

function parseRows(html) {
    const template = document.createElement('template');
    template.innerHTML = html || '';

    return Array.from(template.content.children).filter((el) => el.matches('[data-notify-row]'));
}

/* ============================================================
 * Header bell
 * ============================================================ */
function initBell() {
    const root = document.querySelector('[data-admin-notif]');
    const trigger = root?.querySelector('[data-admin-notif-trigger]');
    const panel = root?.querySelector('[data-admin-menu-panel]');
    const body = root?.querySelector('[data-admin-notif-body]');
    if (!root || !trigger || !panel || !body) return null;

    // The server stamps the page with the time its count was read; anything computed
    // before that (or before a newer answer already applied) is ignored.
    let appliedAt = Number(root.dataset.unreadAt) || 0;
    let appliedCount = Number(root.dataset.unreadCount);
    let lastFetch = 0;
    let fetching = false;

    function renderBadge(count) {
        let badge = trigger.querySelector('.akd-admin-icon-btn__badge');

        if (count <= 0) {
            badge?.remove();
            trigger.setAttribute('aria-label', 'Notifications');
            return;
        }

        if (!badge) {
            badge = document.createElement('span');
            badge.className = 'akd-admin-icon-btn__badge';
            trigger.append(badge);
        }

        badge.textContent = count > 9 ? '9+' : String(count);
        trigger.setAttribute('aria-label', `Notifications, ${count} unread`);
    }

    function renderItems(html) {
        // server-rendered and escaped (menu-item.php)
        body.innerHTML = html.trim()
            ? `<ul class="akd-admin-menu__list">${html}</ul>`
            : '<p class="akd-admin-menu__empty">No notifications yet</p>';
    }

    // The badge is live, so the list must not be older than it. This only READS:
    // the dropdown never marks anything read.
    async function refreshList({ force = false } = {}) {
        if (fetching || (!force && Date.now() - lastFetch < LIST_REFRESH_MS)) return;
        fetching = true;

        try {
            const result = await api(`${API}/recent`);
            if (result.success === false) return;

            apply(result.unread, result.at);
            renderItems(result.html || '');
            lastFetch = Date.now();
        } catch {
            // keep what the page rendered
        } finally {
            fetching = false;
        }
    }

    function apply(count, at) {
        const next = Number(count);
        const stamp = Number(at);
        if (!Number.isFinite(next) || !Number.isFinite(stamp) || stamp < appliedAt) return;

        appliedAt = stamp;
        const value = Math.max(0, Math.floor(next));
        renderBadge(value);

        if (value !== appliedCount) {
            appliedCount = value;
            lastFetch = 0;
            if (panel.classList.contains('is-open')) refreshList({ force: true });
        }
    }

    // sidebar.js toggles the panel on this same click; check the result afterwards.
    trigger.addEventListener('click', () => {
        requestAnimationFrame(() => {
            if (panel.classList.contains('is-open')) refreshList();
        });
    });

    return {
        apply,
        /** The list changed (live row, delete): drop stale items and refetch on next open. */
        invalidate(removedIds = []) {
            lastFetch = 0;
            removedIds.forEach((id) => body.querySelector(`[data-notif-id="${CSS.escape(id)}"]`)?.closest('li')?.remove());
        },
    };
}

/* ============================================================
 * Full Notifications page
 * ============================================================ */
function initPage(bell) {
    const page = document.querySelector('[data-notify-page]');
    const group = page?.querySelector('[data-notify-group]');
    if (!page || !group) return null;

    const emptyEl = page.querySelector('[data-notify-empty]');
    const errorEl = page.querySelector('[data-notify-error]');
    const loadingEl = page.querySelector('[data-notify-loading]');
    const moreWrap = page.querySelector('[data-notify-more]');
    const moreBtn = page.querySelector('[data-notify-load-more]');
    const retryBtn = page.querySelector('[data-notify-retry]');
    const selectAllWrap = page.querySelector('[data-notify-select-all-wrap]');
    const selectAll = page.querySelector('[data-notify-select-all]');
    const pills = Array.from(page.querySelectorAll('[data-filter-value]'));
    const status = page.querySelector('[data-notify-status]');
    const bulkBar = page.querySelector('[data-notify-bulkbar]');
    const bulkCount = page.querySelector('[data-notify-bulk-count]');

    const confirmDialog = useConfirmDialog();
    const queue = createSerialQueue();
    const selected = new Set();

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

    function refreshSelection() {
        const rows = rowsOf();
        const present = new Set(rows.map(rowId));
        selected.forEach((id) => { if (!present.has(id)) selected.delete(id); });

        rows.forEach((row) => {
            const on = selected.has(rowId(row));
            row.classList.toggle('is-selected', on);
            const box = row.querySelector('[data-notify-select]');
            if (box) box.checked = on;
        });

        const count = selected.size;
        bulkBar?.classList.toggle('is-visible', count > 0);
        page.classList.toggle('has-selection', count > 0);
        if (bulkCount) bulkCount.textContent = `${count} selected`;

        if (selectAll) {
            const all = rows.length > 0 && rows.every((row) => selected.has(rowId(row)));
            selectAll.checked = all;
            selectAll.indeterminate = count > 0 && !all;
        }

        if (selectAllWrap) selectAllWrap.hidden = rows.length === 0;
    }

    function syncView() {
        const hasRows = rowsOf().length > 0;

        group.hidden = !hasRows;
        group.classList.toggle('is-loading', state.filtering);
        if (emptyEl) emptyEl.hidden = hasRows || state.error || state.filtering;
        if (errorEl) errorEl.hidden = !state.error;
        if (loadingEl) loadingEl.hidden = !state.filtering;
        if (moreWrap) moreWrap.hidden = !(state.hasMore && !state.error && !state.filtering && hasRows);
    }

    function refreshAll() {
        syncView();
        refreshSelection();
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

    async function loadFilter(value, label) {
        state.filter = value;
        const token = ++state.seq;
        state.filtering = true;
        state.error = false;
        state.loadingMore = false;
        selected.clear();
        refreshAll();

        try {
            const result = await fetchBatch({ type: value });
            if (token !== state.seq) return;

            const rows = parseRows(result.html).filter((row) => !state.removed.has(rowId(row)));
            group.replaceChildren(...rows);
            state.hasMore = Boolean(result.has_more);
            state.nextCursor = result.next_cursor || null;

            announce(rows.length === 0
                ? `No notifications in ${label}.`
                : `Showing ${rows.length} notification${rows.length === 1 ? '' : 's'} in ${label}.`);
        } catch {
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
            selected.delete(entry.id);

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

        bell?.invalidate();
        refreshAll();
    }

    function afterRemove(ids) {
        bell?.invalidate(ids);
        refreshAll();

        // Deleted everything that was loaded but more exist: bring in the next batch.
        if (rowsOf().length === 0 && state.hasMore) loadMore();
    }

    async function deleteOne(row) {
        const title = row.querySelector('.akd-anotif-row__title')?.textContent?.trim() || 'this notification';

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
                afterRemove([id]);
                return snap;
            },
            request: () => api(`${API}/${encodeURIComponent(id)}`, { method: 'DELETE' }),
            commit: (result) => bell?.apply(result.unread, result.at),
            rollback: () => restoreRows(snap.entries, snap.order),
            errorMessage: 'Could not delete the notification.',
            queue,
        });
    }

    async function deleteSelected() {
        const ids = new Set(selected);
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
                afterRemove(rows.map(rowId));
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
                    bell?.apply(last.unread, last.at);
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
    function onNew(data) {
        const key = String(data?.id ?? '');

        if (!key || state.removed.has(key) || group.querySelector(`[data-notify-id="${CSS.escape(key)}"]`)) return;

        const row = parseRows(data.html)[0];
        if (!row) return;

        // Another category is open: the server returns this row when that category is opened.
        if (state.filter !== 'all' && row.dataset.notifyRow !== state.filter) return;

        row.classList.add('is-entering');
        group.prepend(row);
        refreshAll();

        requestAnimationFrame(() => {
            requestAnimationFrame(() => row.classList.remove('is-entering'));
        });

        bell?.invalidate();
        announce(`New notification: ${row.querySelector('.akd-anotif-row__title')?.textContent?.trim() || ''}`);
    }

    // Relative times are re-rendered locally (no server tick needed on the admin side).
    function refreshTimes() {
        group.querySelectorAll('.akd-anotif-row__time[data-ts]').forEach((el) => {
            const ts = Number(el.dataset.ts);
            if (!ts) return;
            const next = relativeTime(ts);
            if (el.textContent !== next) el.textContent = next;
        });
    }

    window.setInterval(() => { if (document.visibilityState === 'visible') refreshTimes(); }, TIME_REFRESH_MS);
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') refreshTimes(); });

    // ---- Wiring -----------------------------------------------------------
    group.addEventListener('change', (event) => {
        const box = event.target.closest('[data-notify-select]');
        const row = box?.closest('[data-notify-row]');
        if (!row) return;

        box.checked ? selected.add(rowId(row)) : selected.delete(rowId(row));
        refreshSelection();
    });

    group.addEventListener('click', (event) => {
        const deleteBtn = event.target.closest('[data-notify-delete]');
        if (deleteBtn) deleteOne(deleteBtn.closest('[data-notify-row]'));
    });

    selectAll?.addEventListener('change', () => {
        rowsOf().forEach((row) => {
            selectAll.checked ? selected.add(rowId(row)) : selected.delete(rowId(row));
        });

        refreshSelection();
    });

    page.querySelector('[data-notify-clear-selection]')?.addEventListener('click', () => {
        selected.clear();
        refreshSelection();
    });

    page.querySelector('[data-notify-bulk-delete]')?.addEventListener('click', deleteSelected);
    moreBtn?.addEventListener('click', loadMore);

    retryBtn?.addEventListener('click', () => {
        // The page-open itself failed (so nothing was marked read): redo it from the top.
        if (state.loadError) {
            window.location.reload();
            return;
        }

        loadFilter(state.filter, pills.find((pill) => pill.getAttribute('aria-pressed') === 'true')?.textContent.trim() || 'All');
    });

    pills.forEach((pill) => {
        pill.addEventListener('click', () => {
            if (pill.getAttribute('aria-pressed') === 'true') return;
            pills.forEach((other) => other.setAttribute('aria-pressed', String(other === pill)));
            loadFilter(pill.dataset.filterValue, pill.textContent.trim());
        });
    });

    refreshAll();

    return {
        onNew,
        boundary: Number(page.dataset.boundary) || 0,
        loadError: state.loadError,
    };
}

/* ============================================================
 * The one stream
 * ============================================================ */
function initStream(bell, page) {
    if (!bell && !page) return;

    const userId = document.getElementById('akdSidebar')?.dataset.userId || 'guest';
    const channel = 'BroadcastChannel' in window ? new BroadcastChannel(`akd-admin-notif:${userId}`) : null;

    channel?.addEventListener('message', (message) => bell?.apply(message.data?.count, message.data?.at));

    const onCount = (data) => {
        bell?.apply(data.count, data.at);
        channel?.postMessage(data);
    };

    // The full page (opened cleanly): its own connection, resuming from the last row it
    // was given (the boundary the server captured when the page opened).
    const live = page && !page.loadError;

    // Every other page: one connection per browser, owned by one tab, relayed to the rest.
    function startShared() {
        let release = () => {};
        const held = new Promise((resolve) => { release = resolve; });
        let cancelled = false;

        navigator.locks.request(`akd-admin-notif-sse:${userId}`, () => {
            if (cancelled) return undefined;

            return held.then(openStream(() => STREAM_URL, { 'notif-count': onCount }));
        }).catch(() => {});

        return () => {
            cancelled = true;
            release();
        };
    }

    let stop = null;

    function start() {
        if (stop) return;

        if (live) {
            let lastRowId = page.boundary;

            stop = openStream(() => `${STREAM_URL}?after=${lastRowId}`, {
                'notif-count': onCount,
                'notif-new': (data) => {
                    lastRowId = Math.max(lastRowId, Number(data?.id) || 0);
                    page.onNew(data);
                },
            });
        } else if (channel && navigator.locks) {
            stop = startShared();
        } else {
            stop = openStream(() => STREAM_URL, { 'notif-count': onCount });
        }
    }

    start();

    // Close promptly on navigation; reconnect if the page returns from the bfcache.
    window.addEventListener('pagehide', () => {
        stop?.();
        stop = null;
    });

    window.addEventListener('pageshow', (event) => {
        if (event.persisted) start();
    });
}

export function initAdminNotifications() {
    const bell = initBell();
    const page = initPage(bell);
    initStream(bell, page);
}