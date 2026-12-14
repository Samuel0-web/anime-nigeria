// resources/js/admin/anca-shared.js
import { api } from '../modules/api';
import { esc } from './anaa-ui';

const BASE = '/admin/api/anca';
const EXPECTED = [403, 404, 409, 422];

// Rule failures come back as { success: false, ... }. Anything else is thrown for handleApiError().
export async function call(path, options = {}) {
    try {
        return (await api(`${BASE}${path}`, options)) ?? {};
    } catch (err) {
        if (EXPECTED.includes(Number(err?.status)) && err.data) return { ...err.data, success: false };
        throw err;
    }
}

// Read-only rows: [label, value, wide]
export const details = (rows) => `
    <dl class="akd-aw-details">
        ${rows.map(([label, value, wide]) => `
            <div${wide ? ' class="akd-aw-details__wide"' : ''}><dt>${esc(label)}</dt><dd>${esc(value || 'Not set')}</dd></div>`).join('')}
    </dl>`;

export const emptyCard = (iconName, title, text, extra = '') => `
    <section class="akd-aw-card akd-aw-empty">
        <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid ${iconName}"></i></span>
        <h2 class="akd-aw-empty__title">${esc(title)}</h2>
        <p class="akd-aw-empty__text">${esc(text)}</p>
        ${extra}
    </section>`;