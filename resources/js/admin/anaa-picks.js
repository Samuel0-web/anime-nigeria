// resources/js/admin/anaa-picks.js
// Anime Awards > Overview > Community Picks: admin-curated catalogue entries highlighted on the member Overview.
// Never derived from nominations, votes or popularity. Editable in every phase until the edition is archived.
//
// Every rule is enforced by the server (maximum 12, archived entries excluded, one pick per entry); the browser
// only disables what the server would refuse and shows its messages. Toast messages never include user-entered
// text; titles only ever go through escapeHtml or textContent.

import Sortable from 'sortablejs';
import { api, handleApiError } from '../modules/api';
import { success, error as notifyError } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { clearFieldError } from './form-utils';
import { watchCounters } from './char-counter';
import { clearErrors, esc, field, note, showErrors } from './anaa-ui';
import { TYPE_LABELS } from './anaa-entry-form';

const API = '/admin/api/anaa';
const FALLBACK_HEX = '#8f8f98';
const SAVE_DELAY = 300;
const SEARCH_DELAY = 300;
const PAGE = 25;

const thumb = (url) => (url
    ? `<img src="${esc(url)}" alt="" loading="lazy" decoding="async">`
    : '<i class="fa-regular fa-image" aria-hidden="true"></i>');

// "From <anime> · Character", or just the type for an anime.
const describe = (item) => [item.parent_title ? `From ${item.parent_title}` : '', TYPE_LABELS[item.entry_type] || item.entry_type]
    .filter(Boolean).join(' · ');

export function initAnaaPicks({ panel, boot, modal }) {
    const confirmDialog = useConfirmDialog();
    const accents = boot.accents || {};
    const state = { items: [], max: 12, labelMax: 40, editable: true, loaded: false, error: false, busy: false, seq: 0 };
    let sortable = null;
    let saveTimer = 0;
    const edition = () => boot.edition || null;
    const hexFor = (token) => (/^#[0-9a-f]{6}$/i.test(accents[token]?.hex || '') ? accents[token].hex : FALLBACK_HEX);
    const accentLabel = (token) => accents[token]?.label || token;

    // =========================================================================
    // List
    // =========================================================================
    function row(pick, editable) {
        return `
            <li class="akd-aw-cand" data-id="${pick.id}">
                ${editable ? `
                    <button type="button" class="akd-aw-cat__handle" data-drag-handle
                        aria-label="Reorder ${esc(pick.title)}. Drag, or press the up and down arrow keys.">
                        <i class="fa-solid fa-grip-vertical" aria-hidden="true"></i>
                    </button>` : ''}
                <span class="akd-aw-cand__thumb">${thumb(pick.image_url)}</span>
                <div class="akd-aw-cand__main">
                    <span class="akd-aw-cand__title">${esc(pick.title)}</span>
                    <p class="akd-aw-cand__sub">${esc(describe(pick))}</p>
                </div>
                ${pick.label ? `<span class="akd-aw-pill">${esc(pick.label)}</span>` : ''}
                ${pick.accent && !pick.image_url
                    ? `<span class="akd-aw-pill" title="Card colour, used because this entry has no image">${esc(accentLabel(pick.accent))}</span>` : ''}
                ${pick.archived ? '<span class="akd-aw-pill" title="The catalogue entry was archived. The pick stays.">Archived</span>' : ''}
                ${editable ? `
                    <button type="button" class="akd-aw-iconbtn" data-pick-action="edit" aria-label="Edit ${esc(pick.title)}" title="Edit">
                        <i class="fa-solid fa-pen" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="akd-aw-iconbtn akd-aw-iconbtn--danger" data-pick-action="remove"
                        aria-label="Remove ${esc(pick.title)}" title="Remove">
                        <i class="fa-regular fa-trash-can" aria-hidden="true"></i>
                    </button>` : ''}
            </li>`;
    }

    function render() {
        sortable?.destroy();
        sortable = null;

        if (!edition()) {
            panel.innerHTML = `
                <section class="akd-aw-card akd-aw-empty">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-star"></i></span>
                    <h2 class="akd-aw-empty__title">No active edition</h2>
                    <p class="akd-aw-empty__text">Create an edition first, then choose its Community Picks.</p>
                    <a class="akd-admin-btn" href="/admin/awards/anaa/setup">Go to Setup</a>
                </section>`;
            return;
        }

        if (state.error) {
            panel.innerHTML = `
                <section class="akd-aw-card akd-aw-empty" role="alert">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-circle-exclamation"></i></span>
                    <h2 class="akd-aw-empty__title">Couldn't load the Community Picks</h2>
                    <p class="akd-aw-empty__text">Check your connection and try again.</p>
                    <button type="button" class="akd-admin-btn" data-pick-action="retry">Try again</button>
                </section>`;
            return;
        }

        if (!state.loaded) {
            panel.innerHTML = '<section class="akd-aw-card akd-aw-empty"><p class="akd-aw-empty__text">Loading the Community Picks...</p></section>';
            return;
        }

        const count = state.items.length;
        const full = count >= state.max;

        const info = !state.editable ? 'This edition is archived, so its Community Picks can no longer be changed.'
            : full ? `The limit of ${state.max} picks is reached. Remove one to add another.`
            : 'Picks appear on the member Overview as soon as there is at least one. You choose them: they never come from nominations or votes.';

        panel.innerHTML = `
            <div class="akd-aw-head">
                <div>
                    <h2 class="akd-aw-head__title">Community Picks</h2>
                    <p class="akd-aw-head__meta">${count} of ${state.max}</p>
                </div>
                <div class="akd-aw-head__badges">
                    <button type="button" class="akd-admin-btn akd-admin-btn--primary" data-pick-action="add" ${state.editable && !full ? '' : 'disabled'}>
                        <i class="fa-solid fa-plus" aria-hidden="true"></i> Add a pick
                    </button>
                </div>
            </div>
            ${note(info)}
            ${count ? `
                <section class="akd-aw-section">
                    <ul class="akd-aw-cands" data-pick-list>${state.items.map((pick) => row(pick, state.editable)).join('')}</ul>
                </section>` : `
                <section class="akd-aw-card akd-aw-empty">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-star"></i></span>
                    <h2 class="akd-aw-empty__title">No Community Picks yet</h2>
                    <p class="akd-aw-empty__text">Highlight catalogue entries on the member Overview. Members see the section once you add the first pick.</p>
                </section>`}`;

        const list = panel.querySelector('[data-pick-list]');

        if (list && state.editable && count > 1) {
            sortable = Sortable.create(list, {
                handle: '[data-drag-handle]',
                animation: 150,
                ghostClass: 'is-ghost',
                chosenClass: 'is-chosen',
                onEnd: () => queueOrderSave(list),
            });
        }
    }

    // Loaded every time the tab is opened, so it never shows stale picks.
    async function load() {
        const e = edition();
        if (!e) { render(); return; }
        const token = ++state.seq;
        state.error = false;
        if (!state.loaded) render();

        try {
            const result = await api(`${API}/editions/${e.id}/picks`);
            if (token !== state.seq) return;
            if (result.success === false) throw new Error(result.message || 'Request failed');
            state.items = result.items || [];
            state.max = result.max ?? 12;
            state.labelMax = result.label_max ?? 40;
            state.editable = result.editable !== false;
            state.loaded = true;
        } catch (err) {
            if (token !== state.seq) return;
            state.error = true;
        }

        render();
    }

    // =========================================================================
    // Reordering (saved a moment after the last move, so a run of arrow-key presses is one request)
    // =========================================================================
    function queueOrderSave(list) {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => saveOrder(list), SAVE_DELAY);
    }

    async function saveOrder(list) {
        const e = edition();
        if (!e || !list.isConnected) return;
        const ids = Array.from(list.children).map((li) => Number(li.dataset.id));
        const current = state.items.map((item) => item.id);
        if (ids.length === current.length && ids.every((id, index) => id === current[index])) return;

        try {
            const result = await api(`${API}/editions/${e.id}/picks/order`, { method: 'PUT', body: { ids } });

            if (result.success === false) {
                notifyError(result.message || 'Could not save the order.');
                load(); // the list may be out of date: fetch it again
                return;
            }

            const byId = new Map(state.items.map((item) => [item.id, item]));
            state.items = ids.map((id) => byId.get(id)).filter(Boolean);
            success(result.message || 'Order saved.');
        } catch (err) {
            handleApiError(err, 'Could not save the order.');
            load();
        }
    }

    panel.addEventListener('keydown', (event) => {
        const handle = event.target.closest('[data-drag-handle]');
        if (!handle || !['ArrowUp', 'ArrowDown'].includes(event.key)) return;
        event.preventDefault();
        const li = handle.closest('[data-id]');
        const list = li.parentElement;
        const neighbour = event.key === 'ArrowUp' ? li.previousElementSibling : li.nextElementSibling;
        if (!neighbour) return;
        event.key === 'ArrowUp' ? list.insertBefore(li, neighbour) : list.insertBefore(neighbour, li);
        handle.focus();
        queueOrderSave(list);
    });

    // =========================================================================
    // Add and edit
    // =========================================================================
    function swatch(token, text, checked) {
        return `
            <label class="akd-aw-swatch" data-style="--accent:${hexFor(token || 'gold')}">
                <input type="radio" name="accent" value="${esc(token)}" ${checked ? 'checked' : ''}>
                <span class="akd-aw-swatch__body">
                    <span class="akd-aw-swatch__dot" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
                    <span class="akd-aw-swatch__label">${esc(text)}</span>
                </span>
            </label>`;
    }

    function openForm(pick = null) {
        const e = edition();
        if (!e || state.busy || !state.editable) return;
        const isEdit = pick !== null;
        if (!isEdit && state.items.length >= state.max) return;
        const chosen = { entry: isEdit ? pick : null };

        const swatches = [swatch('', 'None', !pick?.accent),
            ...Object.entries(accents).map(([token, meta]) => swatch(token, meta.label || token, token === pick?.accent))].join('');

        const template = document.createElement('template');

        template.innerHTML = `
            <form class="akd-aw-form" id="awPickForm" novalidate>
                <div class="akd-admin-field" data-field="entry_id">
                    <span class="akd-admin-field__label">Catalogue entry</span>
                    ${isEdit ? '' : `
                        <div class="akd-aw-picker" data-picker>
                            <div class="akd-aw-search">
                                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                                <input type="search" class="akd-admin-field__input" data-pick-search placeholder="Search the catalogue"
                                    aria-label="Search the catalogue" maxlength="100" autocomplete="off">
                            </div>
                            <ul class="akd-aw-results" data-pick-results role="list"></ul>
                            <p class="akd-admin-field__hint" data-pick-status role="status" aria-live="polite"></p>
                        </div>`}
                    <div class="akd-aw-parent" data-chosen ${isEdit ? '' : 'hidden'}>
                        <span class="akd-aw-parent__title" data-chosen-title></span>
                        ${isEdit ? '' : '<button type="button" class="akd-admin-btn" data-change>Change</button>'}
                    </div>
                    <p class="akd-admin-field__hint" data-chosen-meta></p>
                    <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
                </div>

                ${field({ prefix: 'awpick', name: 'label', label: 'Label', value: pick?.label || '', max: state.labelMax,
                    hint: 'Optional. A short tag shown on the card. Leave it empty for no tag.', attrs: 'autocomplete="off"' })}

                <fieldset class="akd-admin-field akd-aw-fieldset" data-field="accent">
                    <legend class="akd-admin-field__label">Card colour <span class="akd-aw-optional">Optional</span></legend>
                    <div class="akd-aw-palette">${swatches}</div>
                    <p class="akd-admin-field__hint">Members see the entry's image. This colour only fills the card when the entry has no image. None uses gold.</p>
                    <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
                </fieldset>
            </form>`;

        const form = template.content.firstElementChild;
        const entryField = form.querySelector('[data-field="entry_id"]');
        const picker = form.querySelector('[data-picker]');
        const search = form.querySelector('[data-pick-search]');
        const results = form.querySelector('[data-pick-results]');
        const status = form.querySelector('[data-pick-status]');
        const chosenBox = form.querySelector('[data-chosen]');
        const chosenTitle = form.querySelector('[data-chosen-title]');
        const chosenMeta = form.querySelector('[data-chosen-meta]');
        const local = { items: [], total: 0, hasMore: false, q: '', seq: 0 };
        let searchTimer = 0;
        let saving = false;
        let committed = false;
        const selectedAccent = () => form.querySelector('input[name="accent"]:checked')?.value ?? '';

        function paintChosen() {
            const entry = chosen.entry;
            chosenBox.hidden = !entry;
            if (picker) picker.hidden = Boolean(entry);
            chosenTitle.textContent = entry ? entry.title : '';
            chosenMeta.textContent = entry ? describe(entry) : '';
        }

        function renderResults() {
            results.innerHTML = local.items.map((item) => `
                <li>
                    <button type="button" class="akd-aw-results__item" data-entry="${item.id}">
                        <span class="akd-aw-cand__title">${esc(item.title)}</span>
                        <span class="akd-aw-cand__sub">${esc(describe(item))}</span>
                    </button>
                </li>`).join('');

            status.textContent = !local.items.length ? 'No matching entries.'
                : local.hasMore ? `Showing the first ${local.items.length} of ${local.total}. Type to narrow the list.`
                : `${local.total} ${local.total === 1 ? 'entry' : 'entries'}`;
        }

        async function loadAvailable() {
            const token = ++local.seq;
            status.textContent = 'Searching...';

            try {
                const params = new URLSearchParams({ offset: '0', limit: String(PAGE) });
                if (local.q) params.set('q', local.q);
                const result = await api(`${API}/editions/${e.id}/picks/available?${params}`);
                if (token !== local.seq) return;
                if (result.success === false) throw new Error(result.message || 'Request failed');
                local.items = result.items || [];
                local.total = result.total ?? local.items.length;
                local.hasMore = Boolean(result.has_more);
                renderResults();
            } catch (err) {
                if (token !== local.seq) return;
                local.items = [];
                results.replaceChildren();
                status.textContent = "Couldn't load the catalogue.";
            }
        }

        if (picker) {
            search.addEventListener('input', () => {
                clearTimeout(searchTimer);
                searchTimer = setTimeout(() => {
                    local.q = search.value.replace(/\s+/g, ' ').trim();
                    loadAvailable();
                }, SEARCH_DELAY);
            });

            results.addEventListener('click', (event) => {
                const button = event.target.closest('[data-entry]');
                const item = button && local.items.find((entry) => String(entry.id) === button.dataset.entry);
                if (!item) return;
                chosen.entry = item;
                clearFieldError(entryField);
                paintChosen();
            });

            form.querySelector('[data-change]').addEventListener('click', () => {
                chosen.entry = null;
                paintChosen();
                search.focus();
            });

            loadAvailable();
        }

        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'akd-admin-btn';
        cancelBtn.textContent = 'Cancel';
        cancelBtn.addEventListener('click', () => modal.close());
        const saveBtn = document.createElement('button');
        saveBtn.type = 'submit';
        saveBtn.setAttribute('form', form.id);
        saveBtn.className = 'akd-admin-btn akd-admin-btn--primary';
        saveBtn.textContent = isEdit ? 'Save changes' : 'Add pick';
        const footer = document.createDocumentFragment();
        footer.append(cancelBtn, saveBtn);

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (saving) return;
            clearErrors(form);

            if (!isEdit && !chosen.entry) {
                showErrors(form, { errors: { entry_id: 'Choose a catalogue entry.' } });
                return;
            }

            // Read first, before the loading state can touch the form.
            const body = { label: form.elements.label.value.trim(), accent: selectedAccent() || null };
            if (!isEdit) body.entry_id = chosen.entry.id;
            saving = true;
            state.busy = true;
            cancelBtn.disabled = true;
            setLoading(saveBtn, isEdit ? 'Saving...' : 'Adding...');

            try {
                const url = isEdit ? `${API}/picks/${pick.id}` : `${API}/editions/${e.id}/picks`;
                const result = await api(url, { method: isEdit ? 'PUT' : 'POST', body });

                if (result.success === false) {
                    showErrors(form, result);
                    return;
                }

                committed = true;
                success(result.message || 'Community Pick saved.');
                await modal.close();
                await load();
            } catch (err) {
                handleApiError(err, 'Could not save the Community Pick.');
            } finally {
                saving = false;
                state.busy = false;
                cancelBtn.disabled = false;
                clearLoading(saveBtn);
            }
        });

        watchCounters(form);
        paintChosen();
        const snapshot = () => JSON.stringify([chosen.entry?.id ?? null, form.elements.label.value.trim(), selectedAccent()]);
        const initial = snapshot();

        modal.open({
            title: isEdit ? 'Edit Community Pick' : 'Add a Community Pick',
            subtitle: 'Picks are highlighted on the member Overview.',
            content: form,
            footer,
            size: 'lg',
            className: 'akd-aw-modal',
            initialFocus: isEdit ? form.elements.label : search,
            beforeClose: async () => {
                if (committed) return true;
                if (saving) return false;
                if (snapshot() === initial) return true;

                return confirmDialog.ask({
                    title: 'Discard changes?',
                    message: 'You have unsaved changes. Are you sure you want to discard them?',
                    confirmLabel: 'Discard',
                    cancelLabel: 'Continue Editing',
                    destructive: true,
                });
            },
        });
    }

    // =========================================================================
    // Remove
    // =========================================================================
    async function remove(pick) {
        if (state.busy || !state.editable) return;

        const confirmed = await confirmDialog.ask({
            title: 'Remove this Community Pick?',
            message: 'It will no longer appear on the member Overview. The catalogue entry itself is not changed.',
            confirmLabel: 'Remove',
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed) return;
        state.busy = true;

        try {
            const result = await api(`${API}/picks/${pick.id}`, { method: 'DELETE', body: {} });

            if (result.success === false) {
                notifyError(result.message || 'Could not remove the Community Pick.');
                return;
            }

            success(result.message || 'Community Pick removed.');
            state.busy = false;
            await load();
        } catch (err) {
            handleApiError(err, 'Could not remove the Community Pick.');
        } finally {
            state.busy = false;
        }
    }

    panel.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-pick-action]');
        if (!trigger || !panel.contains(trigger)) return;
        const id = Number(trigger.closest('[data-id]')?.dataset.id);
        const pick = state.items.find((item) => item.id === id);

        switch (trigger.dataset.pickAction) {
            case 'add': openForm(); break;
            case 'edit': if (pick) openForm(pick); break;
            case 'remove': if (pick) remove(pick); break;
            case 'retry': state.error = false; load(); break;
            default: break;
        }
    });

    return { show: load };
}