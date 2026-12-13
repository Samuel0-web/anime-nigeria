// Helpers shared by the member Anime Awards scripts.
import { formatDate } from '../modules/user-time';

export function escapeHtml(value) {
    const div = document.createElement('div');
    div.textContent = String(value ?? '');
    return div.innerHTML;
}

const utcFormat = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'UTC',
});

// A moment in the member's own time zone when the shared helper can format it, otherwise UTC. '' when unknown.
export function whenText(iso) {
    if (!iso) return '';

    try {
        const text = formatDate(iso, { hour: 'numeric', minute: '2-digit' });
        if (text) return text;
    } catch (err) {
        // fall through to UTC
    }

    const date = new Date(iso);
    return Number.isNaN(date.getTime()) ? '' : `${utcFormat.format(date)} UTC`;
}

// The message for a failed request: offline, the server's own message, or the fallback.
export function failureOf(err, fallback) {
    if (err.status === 0) return "You're offline. Please check your connection and try again.";
    return err.data?.message || fallback;
}

// The artwork block of a nominee card (matches the voting SCSS).
export function nomineeArt(image) {
    if (image) {
        return `<span class="akd-vote-nominee__art"><img src="${escapeHtml(image)}" alt=""></span>`;
    }

    return '<span class="akd-vote-nominee__art akd-vote-nominee__art--fallback"><i class="fa-solid fa-clapperboard" aria-hidden="true"></i></span>';
}