// The signed-in user's time zone. The server writes it into <meta name="user-timezone">
// on every page (member and admin), so every script resolves it the same way.
const FALLBACK_TIMEZONE = 'Africa/Lagos';

function isValidZone(zone) {
    if (typeof zone !== 'string' || zone === '') return false;

    try {
        new Intl.DateTimeFormat('en', { timeZone: zone });
        return true;
    } catch {
        return false;
    }
}

export function getUserTimezone() {
    const zone = document.querySelector('meta[name="user-timezone"]')?.getAttribute('content');
    return isValidZone(zone) ? zone : FALLBACK_TIMEZONE;
}

// Called after a successful save so the rest of the page follows immediately.
export function setUserTimezone(zone) {
    if (!isValidZone(zone)) return;
    document.querySelector('meta[name="user-timezone"]')?.setAttribute('content', zone);
}

export function formatDate(value, options = {}) {
    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) return '';

    return new Intl.DateTimeFormat(undefined, {
        year: 'numeric', month: 'short', day: 'numeric',
        ...options,
        timeZone: getUserTimezone(),
    }).format(date);
}