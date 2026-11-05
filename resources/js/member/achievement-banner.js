// resources/js/member/achievement-banner.js
// The achievement unlock banner: a compact card that slides in at the top centre for about five seconds.
// It is fed by ONE document event, 'akd:achievement-unlocked', which announcement-unread.js dispatches from
// the member stream. Nothing here opens a connection.
//
// - FIFO queue: one banner at a time.
// - Only a visible tab shows it. A hidden tab keeps the banner queued until it is visible again.
// - A shown-id list in localStorage means a reconnect, a page change or a second tab never repeats a banner.
// - Close button, or swipe up, dismisses it. Clicking the card goes to the achievements page.

const SHOW_MS = 5000;         // time on screen
const RESUME_MS = 2500;       // time left after hover, touch or focus ends
const EXIT_MS = 400;          // matches the CSS transition (150 under reduced motion)
const MAX_AGE_MS = 120000;    // a banner that waited longer than this is dropped (NotificationService::BANNER_WINDOW)
const SEEN_KEY = 'akd-unlock-seen';
const SEEN_TTL_MS = 600000;
const SWIPE_START_PX = 6;
const SWIPE_DISMISS_PX = 40;
const ART_PREFIX = '/uploads/artwork/';
const ICON_PATTERN = /^fa-[a-z0-9-]{1,36}$/;
const FALLBACK_ICON = 'fa-medal';
const FALLBACK_HREF = '/member/achievements';
const queue = [];
const memory = new Set(); // ids claimed on this page, a fallback when localStorage is unavailable
let host = null;
let busy = false;
let current = null;

const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

function safeHref(url) {
    return typeof url === 'string' && url.startsWith('/') && !url.startsWith('//') ? url : FALLBACK_HREF;
}

// First caller wins, across tabs and page loads.
function claim(id) {
    if (memory.has(id)) return false;
    memory.add(id);

    try {
        const now = Date.now();
        const stored = JSON.parse(window.localStorage.getItem(SEEN_KEY) || '{}');
        const seen = {};

        Object.entries(stored).forEach(([key, at]) => {
            if (now - Number(at) < SEEN_TTL_MS) seen[key] = at;
        });

        if (seen[id]) return false;
        seen[id] = now;
        window.localStorage.setItem(SEEN_KEY, JSON.stringify(seen));
    } catch {
        // storage unavailable: the in-memory set still stops repeats within this page
    }

    return true;
}

function buildIcon(name) {
    const icon = document.createElement('i');
    icon.className = `fa-solid ${ICON_PATTERN.test(name) ? name : FALLBACK_ICON}`;
    return icon;
}

function buildArt(art) {
    const wrap = document.createElement('span');
    wrap.className = 'akd-unlock__art';
    wrap.setAttribute('aria-hidden', 'true');

    if (art?.type === 'image' && typeof art.value === 'string'
        && art.value.startsWith(ART_PREFIX) && !art.value.includes('..')
    ) {
        const img = document.createElement('img');
        img.alt = '';
        img.decoding = 'async';
        img.draggable = false;
        img.src = art.value;
        img.addEventListener('error', () => img.replaceWith(buildIcon(FALLBACK_ICON)), { once: true });
        wrap.append(img);
    } else {
        wrap.append(buildIcon(art?.type === 'icon' ? art.value : FALLBACK_ICON));
    }

    return wrap;
}

function buildBanner(data) {
    const root = document.createElement('div');
    root.className = 'akd-unlock';
    const link = document.createElement('a');
    link.className = 'akd-unlock__link';
    link.href = safeHref(data.url);
    link.draggable = false;
    const text = document.createElement('span');
    text.className = 'akd-unlock__text';
    const eyebrow = document.createElement('span');
    eyebrow.className = 'akd-unlock__eyebrow';
    eyebrow.textContent = 'Achievement unlocked';
    const name = document.createElement('span');
    name.className = 'akd-unlock__name';
    name.textContent = data.name;
    text.append(eyebrow, name);
    link.append(buildArt(data.art), text);
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'akd-unlock__close';
    close.setAttribute('data-unlock-close', '');
    close.setAttribute('aria-label', 'Dismiss');
    close.innerHTML = '<i class="fa-solid fa-xmark" aria-hidden="true"></i>'; // static markup, no user data
    root.append(link, close);
    return root;
}

// Swipe up: the card follows the finger upwards; past the threshold it leaves, otherwise it springs back.
function enableSwipe(root) {
    let startY = null;
    let pointerId = null;
    let lift = 0;
    let dragged = false;
    let suppressClick = false;

    const reset = () => {
        root.classList.remove('is-dragging');
        root.style.removeProperty('transform');
        startY = null;
        pointerId = null;
        lift = 0;
        dragged = false;
    };

    root.addEventListener('pointerdown', (event) => {
        if (event.target.closest('[data-unlock-close]')) return;
        if (event.pointerType === 'mouse' && event.button !== 0) return;
        startY = event.clientY;
        pointerId = event.pointerId;
    });

    root.addEventListener('pointermove', (event) => {
        if (startY === null || event.pointerId !== pointerId) return;
        lift = Math.max(0, startY - event.clientY); // upwards only

        if (!dragged && lift >= SWIPE_START_PX) {
            dragged = true;
            root.setPointerCapture(pointerId);
            root.classList.add('is-dragging');
        }

        if (dragged) root.style.transform = `translate3d(-50%, ${-lift}px, 0)`;
    });

    const release = (event, cancelled) => {
        if (startY === null || event.pointerId !== pointerId) return;
        const dismiss = dragged && !cancelled && lift >= SWIPE_DISMISS_PX;

        if (dragged) {
            suppressClick = true; // the click that follows a drag must not follow the link
            window.setTimeout(() => { suppressClick = false; }, 0);
        }

        reset();
        if (dismiss) hide();
    };

    root.addEventListener('pointerup', (event) => release(event, false));
    root.addEventListener('pointercancel', (event) => release(event, true));

    root.addEventListener('click', (event) => {
        if (!suppressClick) return;
        event.preventDefault();
        event.stopPropagation();
    }, true);
}

function hide() {
    if (!current) return;
    const { root } = current;
    window.clearTimeout(current.timer);
    current = null;
    root.classList.remove('is-visible', 'is-dragging');
    root.style.removeProperty('transform'); // from a swipe: the exit continues from where the finger left it

    window.setTimeout(() => {
        root.remove();
        busy = false;
        pump();
    }, reducedMotion() ? 150 : EXIT_MS);
}

function show(item) {
    busy = true;
    const root = buildBanner(item.data);
    const state = { root, timer: null };

    const arm = (ms) => {
        window.clearTimeout(state.timer);
        state.timer = window.setTimeout(hide, ms);
    };

    current = state;
    host.append(root);

    // Never vanish under a pointer or while focused.
    root.addEventListener('pointerenter', () => window.clearTimeout(state.timer));
    root.addEventListener('pointerleave', () => { if (current === state) arm(RESUME_MS); });
    root.addEventListener('focusin', () => window.clearTimeout(state.timer));
    root.addEventListener('focusout', () => { if (current === state) arm(RESUME_MS); });
    root.querySelector('[data-unlock-close]').addEventListener('click', hide);
    enableSwipe(root);
    void root.offsetWidth; // commit the hidden state so the slide-in actually transitions
    root.classList.add('is-visible');
    arm(SHOW_MS);
}

function pump() {
    if (busy || document.visibilityState !== 'visible') return;

    while (queue.length) {
        const item = queue.shift();
        if (Date.now() - item.receivedAt > MAX_AGE_MS) continue; // waited too long in a hidden tab
        if (!claim(item.id)) continue;                           // another tab or page already showed it
        show(item);
        return;
    }
}

function enqueue(data) {
    const id = String(data?.id ?? '');

    if (!/^\d{1,18}$/.test(id) || typeof data.name !== 'string' || data.name === '') return;
    if (memory.has(id) || queue.some((item) => item.id === id)) return;

    queue.push({ id, data, receivedAt: Date.now() });
    pump();
}

export function initAchievementBanner() {
    if (host) return;

    // One persistent live region, so screen readers announce each banner as it is inserted.
    host = document.createElement('div');
    host.className = 'akd-unlock-host';
    host.setAttribute('role', 'status');
    host.setAttribute('aria-live', 'polite');
    host.setAttribute('aria-atomic', 'true');
    document.body.append(host);
    document.addEventListener('akd:achievement-unlocked', (event) => enqueue(event.detail));
    document.addEventListener('visibilitychange', pump);
}