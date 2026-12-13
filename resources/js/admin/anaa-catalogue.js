// resources/js/admin/anaa-catalogue.js
// Anime Awards > Setup > Catalogue: search and filter the catalogue, create/edit/archive entries, and set
// eligibility for the active edition (one at a time or in bulk). Every rule is enforced by the server:
// eligibility only changes while the edition is in Coming soon, and an anime made not eligible also removes
// its characters, openings and fights. Toast messages never include user-entered text.

import { api, handleApiError } from '../modules/api';
import { success, error as notifyError } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { watchCounters } from './char-counter';
import { clearErrors, esc, fmtDay, note, showErrors, switchField, textarea } from './anaa-ui';
import { openEntryForm, TYPE_LABELS, VALUE_LABELS } from './anaa-entry-form';

const API = '/admin/api/anaa';
const PAGE = 25;
const SEARCH_DELAY = 300;
const TYPE_ICONS = { anime: 'fa-tv', character: 'fa-user', openingEnding: 'fa-music', fight: 'fa-hand-fist' };

const plural = (count, one, many) => `${count} ${count === 1 ? one : many}`;

function summary(item) {
    const a = item.attributes || {};
    const label = (value) => VALUE_LABELS[value] || value;

    switch (item.entry_type) {
        case 'anime': return [a.studio, a.format, (a.genres || []).join(', ')].filter(Boolean).join(' · ');
        case 'character': return [a.gender && label(a.gender), a.role && label(a.role)].filter(Boolean).join(' · ');
        case 'openingEnding': return [a.kind && label(a.kind), a.artist].filter(Boolean).join(' · ');
        case 'fight': return [a.kind && label(a.kind)].filter(Boolean).join(' · ');
        default: return '';
    }
}

export function initAnaaCatalogue({ panel, boot, modal, getEdition }) {
    const confirmDialog = useConfirmDialog();
    const vocabulary = boot.vocabulary || {};
    const state = {
        items: [], total: 0, hasMore: false, loading: false, error: false, loaded: false, loadedFor: null, seq: 0, busy: false,
        filters: { q: '', type: '', status: '', archived: false },
        selected: new Set(),
    };
    let searchTimer = 0;

    const edition = () => getEdition();
    const canEditEligibility = () => {
        const e = edition();
        return Boolean(e) && !e.read_only && e.phase === 'coming_soon';
    };

    // =========================================================================
    // Rendering
    // =========================================================================
    function chips(name, label, options, value, disabled = false) {
        return `
            <fieldset class="akd-aw-fieldset akd-aw-chipset" ${disabled ? 'disabled' : ''}>
                <legend class="visually-hidden">${esc(label)}</legend>
                <div class="akd-aw-radios">
                    ${options.map(([optionValue, text]) => `
                        <label class="akd-aw-radio">
                            <input type="radio" name="cat_${name}" value="${esc(optionValue)}" ${optionValue === value ? 'checked' : ''}>
                            <span class="akd-aw-radio__body">${esc(text)}</span>
                        </label>`).join('')}
                </div>
            </fieldset>`;
    }

    function render() {
        const e = edition();
        if (state.loaded && state.loadedFor !== (e?.id ?? null)) state.loaded = false;

        panel.innerHTML = `
            <div class="akd-aw-head">
                <div>
                    <h2 class="akd-aw-head__title">Catalogue</h2>
                    <p class="akd-aw-head__meta" data-total></p>
                </div>
                <div class="akd-aw-head__badges">
                    <button type="button" class="akd-admin-btn akd-admin-btn--primary" data-act="create">
                        <i class="fa-solid fa-plus" aria-hidden="true"></i> New entry
                    </button>
                </div>
            </div>
            ${!e ? note('Create an edition to set eligibility. You can still manage the catalogue.')
                : !canEditEligibility() ? note('Eligibility can only be changed before nominations open.') : ''}

            <div class="akd-aw-toolbar">
                <div class="akd-aw-search">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <input type="search" class="akd-admin-field__input" data-search value="${esc(state.filters.q)}"
                        placeholder="Search the catalogue" aria-label="Search the catalogue" maxlength="100" autocomplete="off">
                </div>
                ${chips('type', 'Type', [['', 'All types'], ...(vocabulary.entry_types || []).map((type) => [type, TYPE_LABELS[type] || type])], state.filters.type)}
                ${chips('status', 'Eligibility', [['', 'Any status'], ['eligible', 'Eligible'], ['ineligible', 'Not eligible'], ['unset', 'Not set']],
                    state.filters.status, !e)}
                <label class="akd-aw-switch">
                    <input type="checkbox" data-archived role="switch" ${state.filters.archived ? 'checked' : ''}>
                    <span class="akd-aw-switch__track" aria-hidden="true"></span>
                    <span class="akd-aw-switch__text">Show archived</span>
                </label>
            </div>

            <div class="akd-aw-selection" data-selection hidden>
                <span data-selection-count aria-live="polite"></span>
                <div class="akd-aw-selection__actions">
                    <button type="button" class="akd-admin-btn" data-act="clear-selection">Clear</button>
                    <button type="button" class="akd-admin-btn" data-act="bulk-ineligible">Make not eligible</button>
                    <button type="button" class="akd-admin-btn akd-admin-btn--primary" data-act="bulk-eligible">Make eligible</button>
                </div>
            </div>

            <div data-entries></div>`;
        renderList();
    }

    function eligibilityChip(item, canElig) {
        if (!edition()) return '';
        const e = item.eligibility;
        const label = e === null ? 'Not set' : (e.eligible ? 'Eligible' : 'Not eligible');
        const tone = e === null ? '' : (e.eligible ? ' akd-aw-badge--live' : ' akd-aw-badge--no');
        const isNew = e?.eligible && e.is_new ? '<span class="akd-aw-badge akd-aw-badge--done">New</span>' : '';
        const chip = canElig && !item.archived
            ? `<button type="button" class="akd-aw-badge${tone}" data-act="eligibility" title="Change eligibility">${label}</button>`
            : `<span class="akd-aw-badge${tone}">${label}</span>`;

        return `${chip}${isNew}`;
    }

    function rowHtml(item, canElig) {
        const selected = state.selected.has(item.id);
        const thumb = item.image_url
            ? `<img src="${esc(item.image_url)}" alt="" loading="lazy" decoding="async">`
            : `<i class="fa-solid ${TYPE_ICONS[item.entry_type] || 'fa-image'}" aria-hidden="true"></i>`;
        const sub = [item.parent_title ? `From ${item.parent_title}` : '', TYPE_LABELS[item.entry_type] || item.entry_type, summary(item)]
            .filter(Boolean).join(' · ');

        return `
            <li class="akd-aw-entry${selected ? ' is-selected' : ''}${item.archived ? ' is-archived' : ''}" data-id="${item.id}">
                ${canElig ? `
                    <label class="akd-aw-check">
                        <input type="checkbox" data-select ${selected ? 'checked' : ''} aria-label="Select ${esc(item.title)}">
                        <span class="akd-aw-check__box" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
                    </label>` : ''}
                <span class="akd-aw-entry__thumb">${thumb}</span>
                <div class="akd-aw-entry__main">
                    <div class="akd-aw-entry__titleline">
                        <button type="button" class="akd-aw-entry__title" data-act="edit">${esc(item.title)}</button>
                        ${item.archived ? '<span class="akd-aw-pill">Archived</span>' : ''}
                    </div>
                    <p class="akd-aw-entry__sub">${esc(sub)}</p>
                </div>
                <div class="akd-aw-entry__meta">
                    ${item.release_date ? `<span class="akd-aw-entry__date">${esc(fmtDay(item.release_date))}</span>` : ''}
                    ${eligibilityChip(item, canElig)}
                </div>
                <div class="akd-aw-entry__actions">
                    <button type="button" class="akd-aw-iconbtn" data-act="edit" aria-label="Edit ${esc(item.title)}" title="Edit">
                        <i class="fa-solid fa-pen" aria-hidden="true"></i>
                    </button>
                    <button type="button" class="akd-aw-iconbtn" data-act="${item.archived ? 'restore' : 'archive'}"
                        aria-label="${item.archived ? 'Restore' : 'Archive'} ${esc(item.title)}" title="${item.archived ? 'Restore' : 'Archive'}">
                        <i class="fa-solid ${item.archived ? 'fa-rotate-left' : 'fa-box-archive'}" aria-hidden="true"></i>
                    </button>
                </div>
            </li>`;
    }

    function renderList() {
        const host = panel.querySelector('[data-entries]');
        if (!host) return;
        const canElig = canEditEligibility();
        const total = panel.querySelector('[data-total]');
        if (total) total.textContent = state.loaded ? plural(state.total, 'entry', 'entries') : '';

        if (state.loading && !state.items.length) {
            host.innerHTML = '<section class="akd-aw-card akd-aw-empty"><p class="akd-aw-empty__text">Loading the catalogue...</p></section>';
        } else if (state.error && !state.items.length) {
            host.innerHTML = `
                <section class="akd-aw-card akd-aw-empty" role="alert">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-circle-exclamation"></i></span>
                    <h2 class="akd-aw-empty__title">Couldn't load the catalogue</h2>
                    <p class="akd-aw-empty__text">Check your connection and try again.</p>
                    <button type="button" class="akd-admin-btn" data-act="retry">Try again</button>
                </section>`;
        } else if (!state.items.length) {
            const filtered = state.filters.q || state.filters.type || state.filters.status;
            host.innerHTML = `
                <section class="akd-aw-card akd-aw-empty">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-film"></i></span>
                    <h2 class="akd-aw-empty__title">${filtered ? 'No entries match' : 'The catalogue is empty'}</h2>
                    <p class="akd-aw-empty__text">${filtered ? 'Try different filters.' : 'Add anime first, then the characters, openings and fights that belong to them.'}</p>
                    ${filtered ? '' : '<button type="button" class="akd-admin-btn akd-admin-btn--primary" data-act="create">New entry</button>'}
                </section>`;
        } else {
            host.innerHTML = `
                ${canElig ? `
                    <div class="akd-aw-entries-head">
                        <label class="akd-aw-check">
                            <input type="checkbox" data-select-all aria-label="Select all entries shown">
                            <span class="akd-aw-check__box" aria-hidden="true"><i class="fa-solid fa-check"></i><i class="fa-solid fa-minus"></i></span>
                        </label>
                        <span>Select all shown</span>
                    </div>` : ''}
                <ul class="akd-aw-entries${state.loading ? ' is-loading' : ''}">${state.items.map((item) => rowHtml(item, canElig)).join('')}</ul>
                ${state.hasMore ? '<div class="akd-aw-more"><button type="button" class="akd-admin-btn" data-act="more">Show more</button></div>' : ''}`;
        }

        updateSelectionUi();
    }

    function updateSelectionUi() {
        const bar = panel.querySelector('[data-selection]');
        if (!bar) return;
        const count = state.selected.size;
        const show = canEditEligibility() && count > 0;

        bar.hidden = !show;
        const label = panel.querySelector('[data-selection-count]');
        if (label) label.textContent = `${count} selected`;

        panel.querySelectorAll('[data-id]').forEach((row) => {
            const on = state.selected.has(Number(row.dataset.id));
            row.classList.toggle('is-selected', on);
            const box = row.querySelector('[data-select]');
            if (box) box.checked = on;
        });

        const all = panel.querySelector('[data-select-all]');

        if (all) {
            const shown = state.items.filter((item) => state.selected.has(item.id)).length;
            all.checked = state.items.length > 0 && shown === state.items.length;
            all.indeterminate = shown > 0 && shown < state.items.length;
        }
    }

    // =========================================================================
    // Loading
    // =========================================================================
    function query(offset, limit) {
        const params = new URLSearchParams({ offset: String(offset), limit: String(limit) });
        const { q, type, status, archived } = state.filters;
        const e = edition();

        if (q) params.set('q', q);
        if (type) params.set('entry_type', type);
        if (status && e) params.set('status', status);
        if (archived) params.set('include_archived', '1');
        if (e) params.set('edition', String(e.id));

        return params.toString();
    }

    // fresh: a new first page (filters changed). Otherwise reload keeps what was already loaded (up to 100).
    async function load({ append = false, fresh = false } = {}) {
        const token = ++state.seq;
        state.loading = true;
        state.error = false;
        renderList();

        try {
            const offset = append ? state.items.length : 0;
            const limit = append || fresh ? PAGE : Math.min(100, Math.max(PAGE, state.items.length));
            const result = await api(`${API}/catalogue?${query(offset, limit)}`);
            if (token !== state.seq) return;
            if (result.success === false) throw new Error(result.message || 'Request failed');

            const incoming = result.items || [];

            if (append) {
                const known = new Set(state.items.map((item) => item.id));
                state.items = state.items.concat(incoming.filter((item) => !known.has(item.id)));
            } else {
                state.items = incoming;
            }

            state.total = result.total ?? state.items.length;
            state.hasMore = Boolean(result.has_more);
            state.loaded = true;
            state.loadedFor = edition()?.id ?? null;
            const ids = new Set(state.items.map((item) => item.id));
            state.selected.forEach((id) => { if (!ids.has(id)) state.selected.delete(id); });
        } catch (err) {
            if (token !== state.seq) return;
            state.error = true;
            if (state.items.length) handleApiError(err, 'Could not refresh the catalogue.');
        } finally {
            if (token === state.seq) {
                state.loading = false;
                renderList();
            }
        }
    }

    // Called when the tab is opened: loads once, and again if the active edition changed.
    function show() {
        if (state.loaded && state.loadedFor === (edition()?.id ?? null)) return;
        load({ fresh: true });
    }

    // =========================================================================
    // Eligibility
    // =========================================================================
    function openEligibility(item) {
        const e = edition();
        if (!e || !canEditEligibility() || state.busy || item.archived) return;

        const isAnime = item.entry_type === 'anime';
        const current = item.eligibility;
        const rule = isAnime
            ? (e.eligibility.start && e.eligibility.end
                ? `An anime must be released between ${fmtDay(e.eligibility.start)} and ${fmtDay(e.eligibility.end)}.`
                : 'Set the edition\'s eligibility dates first.')
            : 'Its anime must be eligible first.';

        const template = document.createElement('template');
        template.innerHTML = `
            <form class="akd-aw-form" id="awEligForm" novalidate>
                ${note(`${rule}${isAnime ? ' Making an anime not eligible also makes its characters, openings and fights not eligible.' : ''}`)}
                ${switchField({ prefix: 'awel', name: 'eligible', label: 'Eligibility', text: `Eligible in the ${e.award_year} edition`, checked: current?.eligible === true })}
                ${isAnime ? switchField({ prefix: 'awel', name: 'is_new', label: 'New to the awards', text: 'Mark as new', checked: current?.is_new === true }) : ''}
                ${textarea({ prefix: 'awel', name: 'note', label: 'Note', value: current?.note || '', max: 255, rows: 2 })}
            </form>`;
        const form = template.content.firstElementChild;

        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'akd-admin-btn';
        cancelBtn.textContent = 'Cancel';
        cancelBtn.addEventListener('click', () => modal.close());

        const saveBtn = document.createElement('button');
        saveBtn.type = 'submit';
        saveBtn.setAttribute('form', form.id);
        saveBtn.className = 'akd-admin-btn akd-admin-btn--primary';
        saveBtn.textContent = 'Save';

        const footer = document.createDocumentFragment();
        footer.append(cancelBtn, saveBtn);
        let saving = false;

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (saving) return;

            const body = {
                eligible: form.elements.eligible.checked,
                is_new: isAnime ? form.elements.is_new.checked : false,
                note: form.elements.note.value.trim(),
            };

            saving = true;
            state.busy = true;
            clearErrors(form);
            cancelBtn.disabled = true;
            setLoading(saveBtn, 'Saving...');

            try {
                const result = await api(`${API}/editions/${e.id}/eligibility/${item.id}`, { method: 'PUT', body });

                if (result.success === false) {
                    showErrors(form, result);
                    return;
                }

                const cascaded = Number(result.cascaded) || 0;
                success(`${result.message || 'Eligibility saved.'}${cascaded ? ` ${cascaded} linked ${cascaded === 1 ? 'entry was' : 'entries were'} also made not eligible.` : ''}`);
                await modal.close();
                state.busy = false;
                await load();
            } catch (err) {
                handleApiError(err, 'Could not save the eligibility.');
            } finally {
                saving = false;
                state.busy = false;
                cancelBtn.disabled = false;
                clearLoading(saveBtn);
            }
        });

        watchCounters(form);

        modal.open({
            title: 'Eligibility',
            subtitle: item.title,
            content: form,
            footer,
            size: 'sm',
            className: 'akd-aw-modal',
        });
    }

    function showBulkErrors(result) {
        const entries = Object.entries(result.errors || {});

        if (!entries.length) {
            notifyError(result.message || 'Could not update the eligibility.');
            return;
        }

        const list = document.createElement('ul');
        list.className = 'akd-aw-errorlist';

        entries.forEach(([key, message]) => {
            const entry = state.items.find((item) => String(item.id) === key);
            const li = document.createElement('li');
            const title = document.createElement('strong');
            title.textContent = entry ? entry.title : 'Selection';
            const text = document.createElement('span');
            text.textContent = message;
            li.append(title, text);
            list.appendChild(li);
        });

        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'akd-admin-btn';
        close.textContent = 'Close';
        close.addEventListener('click', () => modal.close());
        const footer = document.createDocumentFragment();
        footer.append(close);

        modal.open({
            title: 'Nothing was changed',
            subtitle: result.message || 'Some entries could not be updated.',
            content: list,
            footer,
            size: 'sm',
            className: 'akd-aw-modal',
        });
    }

    async function bulk(eligible) {
        const e = edition();
        if (!e || !canEditEligibility() || state.busy || !state.selected.size) return;

        const ids = Array.from(state.selected);

        if (!eligible) {
            const confirmed = await confirmDialog.ask({
                title: `Make ${plural(ids.length, 'entry', 'entries')} not eligible?`,
                message: 'Any anime in the selection also makes its characters, openings and fights not eligible in this edition.',
                confirmLabel: 'Make not eligible',
                cancelLabel: 'Cancel',
                destructive: true,
            });

            if (!confirmed) return;
        }

        state.busy = true;

        try {
            const result = await api(`${API}/editions/${e.id}/eligibility`, { method: 'PUT', body: { ids, eligible } });

            if (result.success === false) {
                showBulkErrors(result);
                return;
            }

            state.selected.clear();
            success(result.message || 'Eligibility saved.');
            state.busy = false;
            await load();
        } catch (err) {
            handleApiError(err, 'Could not update the eligibility.');
        } finally {
            state.busy = false;
        }
    }

    async function setArchived(item, archived) {
        if (state.busy) return;
        state.busy = true;

        try {
            const result = await api(`${API}/catalogue/${item.id}/archived`, { method: 'PUT', body: { archived } });

            if (result.success === false) {
                notifyError(result.message || 'Could not update the entry.');
                return;
            }

            success(result.message || (archived ? 'Entry archived.' : 'Entry restored.'));
            state.busy = false;
            await load();
        } catch (err) {
            handleApiError(err, 'Could not update the entry.');
        } finally {
            state.busy = false;
        }
    }

    const openForm = (item = null) => {
        if (state.busy) return;
        openEntryForm({ modal, vocabulary, item, onSaved: () => load() });
    };

    // =========================================================================
    // Events (the panel element persists; its content is replaced)
    // =========================================================================
    panel.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-act]');
        if (!trigger || !panel.contains(trigger)) return;

        const id = Number(trigger.closest('[data-id]')?.dataset.id);
        const item = state.items.find((entry) => entry.id === id);

        switch (trigger.dataset.act) {
            case 'create': openForm(); break;
            case 'edit': if (item) openForm(item); break;
            case 'eligibility': if (item) openEligibility(item); break;
            case 'archive': if (item) setArchived(item, true); break;
            case 'restore': if (item) setArchived(item, false); break;
            case 'more':
                setLoading(trigger, 'Loading...');
                load({ append: true }).finally(() => clearLoading(trigger));
                break;
            case 'retry': load({ fresh: true }); break;
            case 'bulk-eligible': bulk(true); break;
            case 'bulk-ineligible': bulk(false); break;
            case 'clear-selection':
                state.selected.clear();
                updateSelectionUi();
                break;
            default: break;
        }
    });

    panel.addEventListener('change', (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement)) return;

        if (input.name === 'cat_type' || input.name === 'cat_status') {
            state.filters[input.name === 'cat_type' ? 'type' : 'status'] = input.value;
            load({ fresh: true });
        } else if (input.hasAttribute('data-archived')) {
            state.filters.archived = input.checked;
            load({ fresh: true });
        } else if (input.hasAttribute('data-select-all')) {
            state.items.forEach((item) => (input.checked ? state.selected.add(item.id) : state.selected.delete(item.id)));
            updateSelectionUi();
        } else if (input.hasAttribute('data-select')) {
            const id = Number(input.closest('[data-id]')?.dataset.id);
            input.checked ? state.selected.add(id) : state.selected.delete(id);
            updateSelectionUi();
        }
    });

    panel.addEventListener('input', (event) => {
        if (!event.target.matches('[data-search]')) return;
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
            state.filters.q = event.target.value.replace(/\s+/g, ' ').trim();
            load({ fresh: true });
        }, SEARCH_DELAY);
    });

    return { render, show };
}