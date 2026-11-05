import { api } from './api.js';
import { optimistic, createSerialQueue } from './optimistic.js';

// STORAGE_KEY is the old per-browser choice, read only for the one-time import.
// SYNC_KEY only tells other open tabs that the accent changed.
const STORAGE_KEY = 'anime-nigeria:accent';
const SYNC_KEY = 'anime-nigeria:accent-sync';
const DEFAULT_ACCENT = 'sakura';
const LEGACY_ACCENTS = { emerald: 'lime', rose: 'orange' };
const ACCENT_OPTIONS = [
    { id: 'sakura', label: 'Sakura' },
    { id: 'crimson', label: 'Crimson' },
    { id: 'amethyst', label: 'Amethyst' },
    { id: 'azure', label: 'Azure' },
    { id: 'lime', label: 'Lime' },
    { id: 'amber', label: 'Amber' },
    { id: 'teal', label: 'Teal' },
    { id: 'orange', label: 'Orange' },
];
const ACCENT_IDS = new Set(ACCENT_OPTIONS.map(({ id }) => id));

function normaliseAccent(value) {
    const migrated = typeof value === 'string' ? (LEGACY_ACCENTS[value] ?? value) : value;
    return typeof migrated === 'string' && ACCENT_IDS.has(migrated) ? migrated : DEFAULT_ACCENT;
}

// The server renders the saved accent onto <html> on every page, so the DOM is the source of truth.
function readAccent() {
    return normaliseAccent(document.documentElement.getAttribute('data-an-accent'));
}

function readLegacyAccent() {
    try {
        const stored = window.localStorage.getItem(STORAGE_KEY);
        if (typeof stored !== 'string') return null;
        const migrated = LEGACY_ACCENTS[stored] ?? stored;
        return ACCENT_IDS.has(migrated) ? migrated : null;
    } catch {
        return null;
    }
}

function applyAccent(accent) {
    document.documentElement.setAttribute('data-an-accent', accent);
}

function persistAccent(accent) {
    try {
        window.localStorage.setItem(SYNC_KEY, `${accent}|${Date.now()}`);
    } catch {
        // Privacy settings can deny storage. The current-page preference still works.
    }
}

function optionLabel(accent) {
    return ACCENT_OPTIONS.find((option) => option.id === accent)?.label ?? 'Sakura';
}

function buildPicker(currentAccent) {
    const picker = document.createElement('div');
    picker.className = 'akd-accent-preference';

    const options = document.createElement('div');
    options.className = 'akd-accent-preference__options';
    options.setAttribute('role', 'radiogroup');
    options.setAttribute('aria-label', 'Accent color');

    ACCENT_OPTIONS.forEach(({ id, label }) => {
        const selected = id === currentAccent;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'akd-accent-option';
        button.setAttribute('role', 'radio');
        button.setAttribute('aria-checked', String(selected));
        button.setAttribute('aria-label', label);
        button.dataset.accentOption = id;
        button.dataset.selected = String(selected);
        button.tabIndex = selected ? 0 : -1;

        const swatch = document.createElement('span');
        swatch.className = 'akd-accent-option__swatch';
        swatch.setAttribute('aria-hidden', 'true');

        const name = document.createElement('span');
        name.className = 'akd-accent-option__label';
        name.textContent = label;

        const check = document.createElement('i');
        check.className = 'fa-solid fa-check akd-accent-option__check';
        check.setAttribute('aria-hidden', 'true');

        button.append(swatch, name, check);
        options.append(button);
    });

    picker.append(options);
    return picker;
}

const IMPORT_ENDPOINT = '/member/api/settings/preferences'; // accepts every signed-in role

export function initAccentColor() {
    const accent = readAccent();
    applyAccent(accent);

    if (!window.__anAccentStorageListener) {
        window.__anAccentStorageListener = true;
        window.addEventListener('storage', (event) => {
            if (event.key === SYNC_KEY && event.newValue) {
                applyAccent(normaliseAccent(event.newValue.split('|')[0]));
            }
        });
    }

    syncLegacyAccent();
    return accent;
}

// An account with no saved accent adopts this browser's earlier choice once. Silent and best
// effort: a failure just means it is tried again on the next page load. Once the account has a
// saved accent, the old browser value is removed so it can never leak into another account.
async function syncLegacyAccent() {
    const html = document.documentElement;
    const state = html.getAttribute('data-an-accent-saved');

    if (state === '1') {
        try { window.localStorage.removeItem(STORAGE_KEY); } catch { /* storage denied */ }
        return;
    }

    if (state !== '0') return;
    const legacy = readLegacyAccent();
    if (legacy === null) return;
    html.setAttribute('data-an-accent-saved', 'pending'); // one attempt per page
    applyAccent(legacy);

    try {
        const response = await api(IMPORT_ENDPOINT, { method: 'PUT', body: { accent: legacy } });
        const saved = response.success !== false;
        html.setAttribute('data-an-accent-saved', saved ? '1' : '0');

        if (saved) {
            try { window.localStorage.removeItem(STORAGE_KEY); } catch { /* storage denied */ }
        }
    } catch {
        html.setAttribute('data-an-accent-saved', '0');
    }
}

export function initAccentPreference(root = document, modal) {
    const row = root.querySelector('[data-settings-row="accent"]');
    const trigger = row?.querySelector('[data-accent-trigger]');
    const status = row?.querySelector('[data-accent-status]');
    if (!row || !trigger || !status || !modal || row.dataset.initialised === 'true') return;

    row.dataset.initialised = 'true';

    const updateStatus = (accent) => {
        status.textContent = optionLabel(accent);
    };

    updateStatus(readAccent());
    const endpoint = `${root.dataset?.settingsEndpoint || '/member/api/settings'}/preferences`;
    const queue = createSerialQueue();

    trigger.addEventListener('click', () => {
        const currentAccent = readAccent();
        const picker = buildPicker(currentAccent);
        const options = [...picker.querySelectorAll('[data-accent-option]')];

        const select = (accent) => {
            const selected = normaliseAccent(accent);

            if (selected === readAccent()) {
                modal.close();
                return;
            }

            optimistic({
                apply: () => {
                    const previous = readAccent();
                    applyAccent(selected);
                    updateStatus(selected);
                    return previous;
                },
                request: () => api(endpoint, { method: 'PUT', body: { accent: selected } }),
                commit: (result) => {
                    const saved = normaliseAccent(result.data.preferences.accent);
                    applyAccent(saved);
                    updateStatus(saved);
                    persistAccent(saved);
                    document.documentElement.setAttribute('data-an-accent-saved', '1');
                },
                rollback: (previous) => {
                    applyAccent(previous);
                    updateStatus(previous);
                },
                errorMessage: 'Unable to save your accent color.',
                queue,
            });

            modal.close();
        };

        options.forEach((option, index) => {
            option.addEventListener('click', () => select(option.dataset.accentOption));
            option.addEventListener('keydown', (event) => {
                const direction = event.key === 'ArrowRight' || event.key === 'ArrowDown' ? 1
                    : event.key === 'ArrowLeft' || event.key === 'ArrowUp' ? -1 : 0;

                if (direction) {
                    event.preventDefault();
                    const next = options[(index + direction + options.length) % options.length];
                    next.focus();
                    select(next.dataset.accentOption);
                }
            });
        });

        modal.open({
            title: 'Accent color',
            subtitle: 'Choose the color used for selected controls, highlights, and focus states.',
            content: picker,
            className: 'akd-modal--accent',
        });
    });
}