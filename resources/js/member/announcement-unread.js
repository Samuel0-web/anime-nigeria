// resources/js/member/announcement-unread.js
import { openStream } from '../modules/event-stream';

// Live unread state for the member area, over the single /member/stream/events stream.
//
//   event: unread       sidebar "Announcements" badge
//   event: notif-count  header bell badge
//
// On the full Notifications page ONLY, the same connection also carries:
//   event: notif-new    a new row            -> document event 'akd:notif-new'
//   event: clock        relative-time tick   -> document event 'akd:clock'
// That page needs ?after=<boundary> to receive rows, so it runs its own connection
// instead of sharing the leader's. Every other page shares one connection per browser
// (Web Locks leader election + BroadcastChannel), as before.
//
// Other modules react through document events ('akd:notif-count', 'akd:notif-new',
// 'akd:clock') and update the bell through the exported applyNotifCount().

const LINK_SELECTOR = '.akd-sidebar__nav a.akd-sidebar__link[href="/member/announcements"]';
const STREAM_URL = '/member/stream/events';
const badgeText = (count) => (count > 99 ? '99+' : String(count));

// Same structure akd_render_nav_badge() produces: .akd-sidebar__badge followed
// by a visually-hidden label. Zero removes both.
function renderBadge(link, count) {
    let badge = link.querySelector(':scope > .akd-sidebar__badge');
    let label = link.querySelector(':scope > .visually-hidden');

    if (count <= 0) {
        badge?.remove();
        label?.remove();
        return;
    }

    if (!badge) {
        badge = document.createElement('span');
        badge.className = 'akd-sidebar__badge';
        badge.setAttribute('aria-hidden', 'true');
        link.append(badge);
    }

    if (!label) {
        label = document.createElement('span');
        label.className = 'visually-hidden';
        link.append(label);
    }

    badge.textContent = badgeText(count);
    label.textContent = `${count} new announcement${count === 1 ? '' : 's'}`;
}

// Same structure and aria-label the member header renders.
function renderBellBadge(count) {
    const trigger = document.querySelector('[data-notif-trigger]');
    if (!trigger) return;
    let badge = trigger.querySelector('.akd-header__badge');

    if (count <= 0) {
        badge?.remove();
        trigger.setAttribute('aria-label', 'Notifications');
        return;
    }

    if (!badge) {
        badge = document.createElement('span');
        badge.className = 'akd-header__badge';
        trigger.append(badge);
    }

    badge.textContent = count > 9 ? '9+' : String(count);
    trigger.setAttribute('aria-label', `Notifications, ${count} unread`);
}

// The server stamps each page (and every event/response) with the time its count was
// read. Anything computed before the page rendered, or before a newer answer already
// applied, is ignored, so a late in-flight event can never bring back a cleared badge.
let announceLink = null;
let appliedAnnounceAt = 0;
let appliedNotifAt = 0;
let appliedNotifCount = null;

function applyUnread(state) {
    const count = Number(state?.count);
    const at = Number(state?.at);
    if (!announceLink || !Number.isFinite(count) || !Number.isFinite(at) || at < appliedAnnounceAt) return;
    appliedAnnounceAt = at;
    renderBadge(announceLink, Math.max(0, Math.floor(count)));
}

/** Sets the bell badge. Used by stream events and by API responses that carry { unread, at }. */
export function applyNotifCount(count, at) {
    const next = Number(count);
    const stamp = Number(at);
    if (!Number.isFinite(next) || !Number.isFinite(stamp) || stamp < appliedNotifAt) return;
    appliedNotifAt = stamp;
    const value = Math.max(0, Math.floor(next));
    renderBellBadge(value);

    if (value !== appliedNotifCount) {
        appliedNotifCount = value;
        document.dispatchEvent(new CustomEvent('akd:notif-count', { detail: { count: value } }));
    }
}

function announceUnlock(data) {
    document.dispatchEvent(new CustomEvent('akd:achievement-unlocked', { detail: data }));
}

export function initAnnouncementUnread() {
    const sidebar = document.getElementById('akdSidebar');
    if (!sidebar) return;
    const bell = document.querySelector('[data-notif-root]');
    const userId = sidebar.dataset.userId || 'guest';
    announceLink = sidebar.querySelector(LINK_SELECTOR);
    appliedAnnounceAt = Number(sidebar.dataset.unreadAt) || 0;
    appliedNotifAt = Number(bell?.dataset.unreadAt) || 0;
    appliedNotifCount = bell?.dataset.unreadCount !== undefined ? Number(bell.dataset.unreadCount) : null;

    // Rows are only streamed when the page opened cleanly (it has a boundary to resume from).
    const livePage = document.querySelector('[data-notify-page]');
    const live = livePage && livePage.dataset.loadError !== '1' ? livePage : null;

    const channel = 'BroadcastChannel' in window
        ? new BroadcastChannel(`akd-unread:${userId}`) : null
    ;

    const relay = (event, data) => channel?.postMessage({ event, data });

    channel?.addEventListener('message', (message) => {
        const { event, data } = message.data || {};
        if (event === 'unread') applyUnread(data);
        else if (event === 'notif-count') applyNotifCount(data?.count, data?.at);
        else if (event === 'achievement-unlocked') announceUnlock(data);
    });

    const countHandlers = () => ({
        unread: (data) => { applyUnread(data); relay('unread', data); },
        'notif-count': (data) => { applyNotifCount(data.count, data.at); relay('notif-count', data); },
        'achievement-unlocked': (data) => { announceUnlock(data); relay('achievement-unlocked', data); },
    });

    // One tab owns the shared connection (Web Locks leader election) and relays to the
    // others. When it closes, the lock passes to the next waiting tab.
    function startShared() {
        let release = () => {};
        const held = new Promise((resolve) => { release = resolve; });
        let cancelled = false;

        navigator.locks.request(`akd-unread-sse:${userId}`, () => {
            if (cancelled) return undefined;

            return held.then(openStream(() => STREAM_URL, countHandlers()));
        }).catch(() => {});

        return () => {
            cancelled = true;
            release();
        };
    }

    // The Notifications page: its own connection, resuming from the last row it was given
    // (the boundary the server captured when the page opened) so nothing is missed or repeated.
    function startDedicated(page) {
        let lastRowId = Number(page.dataset.boundary) || 0;

        return openStream(
            () => `${STREAM_URL}?topics=unread,notifications,banners,clock&after=${lastRowId}`,
            {
                ...countHandlers(),
                'notif-new': (data) => {
                    lastRowId = Math.max(lastRowId, Number(data?.id) || 0);
                    document.dispatchEvent(new CustomEvent('akd:notif-new', { detail: data }));
                },
                clock: (data) => document.dispatchEvent(new CustomEvent('akd:clock', { detail: data })),
            }
        );
    }

    let stop = null;

    function start() {
        if (stop) return;

        if (live) stop = startDedicated(live);
        else if (channel && navigator.locks) stop = startShared();
        else stop = openStream(() => STREAM_URL, countHandlers());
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