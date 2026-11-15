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
        ...(options.dateStyle ? {} : { year: 'numeric', month: 'short', day: 'numeric' }),
        ...options,
        timeZone: getUserTimezone(),
    }).format(date);
}

export function formatDateTime(value, options = {}) {
    return formatDate(value, { ...(options.timeStyle ? {} : { hour: 'numeric', minute: '2-digit' }), ...options });
}

function zonedParts(date, timezone) {
    return Object.fromEntries(new Intl.DateTimeFormat('en-GB', {
        timeZone: timezone,
        year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).formatToParts(date).filter(({ type }) => type !== 'literal').map(({ type, value }) => [type, Number(value)]));
}

export function toLocalDateTimeInput(value) {
    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) return '';

    const { year, month, day, hour, minute } = zonedParts(date, getUserTimezone());
    return `${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}T${String(hour).padStart(2, '0')}:${String(minute).padStart(2, '0')}`;
}

export function localDateTimeInputToIso(value) {
    const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/.exec(value);
    if (!match) return null;

    const [year, month, day, hour, minute] = match.slice(1).map(Number);
    const wallTime = Date.UTC(year, month - 1, day, hour, minute);
    const normalized = new Date(wallTime);

    if (normalized.getUTCFullYear() !== year || normalized.getUTCMonth() + 1 !== month
        || normalized.getUTCDate() !== day || normalized.getUTCHours() !== hour
        || normalized.getUTCMinutes() !== minute) return null;

    const timezone = getUserTimezone();
    let instant = wallTime;

    for (let attempt = 0; attempt < 4; attempt++) {
        const parts = zonedParts(new Date(instant), timezone);
        const representedWallTime = Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute);
        const difference = wallTime - representedWallTime;
        if (difference === 0) break;
        instant += difference;
    }

    const result = zonedParts(new Date(instant), timezone);
    if (result.year !== year || result.month !== month || result.day !== day
        || result.hour !== hour || result.minute !== minute) return null;

    return new Date(instant).toISOString();
}