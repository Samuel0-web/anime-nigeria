// resources/js/admin/anaa-setup.js
// Anime Awards > Setup. Built here: the Edition tab (settings, runoff rules, create, activate) and the
// Periods tab. The other tabs are static cards until their steps are built.
//
// Every rule is enforced by the server. The browser only disables what the server would refuse and
// shows the server's own field errors. Toast messages never include user-entered text (the toast
// module renders its message as HTML); user text only ever goes through escapeHtml.

import { api, handleApiError } from '../modules/api';
import { success, error as notifyError } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useModal } from '../modules/modal';
import { counterMarkup, refreshCounters, watchCounters } from './char-counter';
import { initAnaaCategories } from './anaa-categories';
import { clearErrors, collect, esc, field, note, radios, showErrors, textarea } from './anaa-ui';
import { setFieldError, clearFieldError } from './form-utils';
import { initAnaaCatalogue } from './anaa-catalogue';
import { initAnaaShortlists } from './anaa-shortlists';

const API = '/admin/api/anaa';
const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp'];
const IMAGE_MAX_BYTES = 5 * 1024 * 1024;
const PHASES = { coming_soon: 'Coming soon', nominations: 'Nominations', voting: 'Voting', winners: 'Winners', archived: 'Archived' };

const STATUSES = { scheduled: 'Scheduled', active: 'Open', awaiting_review: 'Awaiting review',
    ready_for_transition: 'Ready for the next phase', published: 'Published', archived: 'Archived' };

const STATUS_TONES = { active: 'live', awaiting_review: 'attention', ready_for_transition: 'attention', published: 'done' };

// Awards times are UTC on purpose: UTC is authoritative for the whole awards system.
const dayFormat = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });

const instantFormat = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'UTC',
});

const fmtDay = (ymd) => (/^\d{4}-\d{2}-\d{2}$/.test(ymd || '') ? dayFormat.format(new Date(`${ymd}T00:00:00Z`)) : '');

function fmtInstant(iso) {
    const date = new Date(iso || '');
    return Number.isNaN(date.getTime()) ? '' : `${instantFormat.format(date)} UTC`;
}

function nextDay(ymd) {
    const date = new Date(`${ymd}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + 1);
    return date.toISOString().slice(0, 10);
}

function heroBlock(edition) {
    const locked = edition.read_only ? 'disabled' : '';

    return `
        <div class="akd-admin-field" data-field="hero_image">
            <span class="akd-admin-field__label">Hero image</span>
            <div class="akd-aw-image">
                <div class="akd-aw-image__preview">${edition.hero_image_url
                    ? `<img src="${esc(edition.hero_image_url)}" alt="">`
                    : '<i class="fa-regular fa-image" aria-hidden="true"></i>'}</div>
                <div class="akd-aw-image__controls">
                    <input type="file" accept="image/png,image/jpeg,image/webp" hidden data-hero-input aria-label="Choose hero image">
                    <div class="akd-aw-image__buttons">
                        <button type="button" class="akd-admin-btn" data-action="hero-choose" ${locked}>
                            <i class="fa-regular fa-image" aria-hidden="true"></i> ${edition.hero_image ? 'Replace image' : 'Choose image'}
                        </button>
                        ${edition.hero_image ? `<button type="button" class="akd-admin-btn akd-admin-btn--ghost akd-admin-btn--danger" data-action="hero-remove" ${locked}>Remove</button>` : ''}
                    </div>
                    <p class="akd-admin-field__hint">PNG, JPG or WebP, up to 5MB. It uploads as soon as you choose it.</p>
                </div>
            </div>
            <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
        </div>`;
}

// =============================================================================
// Page
// =============================================================================
export function initAnaaSetup() {
    const root = document.getElementById('akdAnaaSetup');
    const dataEl = document.getElementById('akdAnaaSetupData');
    if (!root || !dataEl) return;
    const boot = JSON.parse(dataEl.textContent || '{}');
    const modal = useModal();
    const state = { edition: boot.edition || null, editions: boot.editions || [], busy: false };
    const panels = {};
    root.querySelectorAll('[data-aw-panel]').forEach((panel) => { panels[panel.dataset.awPanel] = panel; });
    const tabs = Array.from(root.querySelectorAll('[data-aw-tab]'));
    const categories = initAnaaCategories({ panel: panels.categories, boot, modal, getEdition: () => state.edition });
    const catalogue = initAnaaCatalogue({ panel: panels.catalogue, boot, modal, getEdition: () => state.edition });
    const shortlists = initAnaaShortlists({ panel: panels.shortlists, modal, getEdition: () => state.edition, refreshEdition: () => refresh() });

    // -------------------------------------------------------------------------
    // Tabs
    // -------------------------------------------------------------------------
    function setTab(name, { focus = false } = {}) {
        if (!panels[name]) return;

        tabs.forEach((button) => {
            const active = button.dataset.awTab === name;
            button.setAttribute('aria-selected', String(active));
            button.tabIndex = active ? 0 : -1;
            if (active && focus) button.focus();
        });

        Object.entries(panels).forEach(([key, panel]) => { panel.hidden = key !== name; });
        if (name === 'catalogue') catalogue.show();
        if (name === 'shortlists') shortlists.show();
        history.replaceState(null, '', name === 'edition' ? location.pathname : `#${name}`);
    }

    tabs.forEach((button) => {
        button.addEventListener('click', () => setTab(button.dataset.awTab));

        button.addEventListener('keydown', (event) => {
            const order = tabs.map((item) => item.dataset.awTab);
            const current = order.indexOf(tabs.find((item) => item.getAttribute('aria-selected') === 'true')?.dataset.awTab);
            let next = null;

            if (event.key === 'ArrowRight') next = order[(current + 1) % order.length];
            else if (event.key === 'ArrowLeft') next = order[(current - 1 + order.length) % order.length];
            else if (event.key === 'Home') next = order[0];
            else if (event.key === 'End') next = order[order.length - 1];

            if (next) {
                event.preventDefault();
                setTab(next, { focus: true });
            }
        });
    });

    // -------------------------------------------------------------------------
    // Edition tab
    // -------------------------------------------------------------------------
    function editionHead(edition) {
        const tone = STATUS_TONES[edition.status];

        return `
            <div class="akd-aw-head">
                <div>
                    <h2 class="akd-aw-head__title">${esc(edition.award_year)} edition</h2>
                    <p class="akd-aw-head__meta">${esc(PHASES[edition.phase] || edition.phase)}</p>
                </div>
                <div class="akd-aw-head__badges">
                    <span class="akd-aw-badge${tone ? ` akd-aw-badge--${tone}` : ''}">${esc(STATUSES[edition.status] || edition.status)}</span>
                    ${edition.is_active ? '<span class="akd-aw-pill">Active</span>' : ''}
                </div>
            </div>`;
    }

    function editionForm(edition) {
        const readOnly = edition.read_only;
        const lockedAfterStart = readOnly || edition.phase !== 'coming_soon';
        const lockHint = lockedAfterStart && !readOnly ? 'Locked once nominations have opened.' : '';

        return `
            <form class="akd-aw-form" data-form="edition" novalidate>
                <section class="akd-aw-section">
                    <h3 class="akd-aw-section__title">Basics</h3>
                    <div class="akd-aw-fields">
                        ${field({ name: 'award_year', label: 'Award year', type: 'number', value: edition.award_year,
                            disabled: lockedAfterStart, hint: lockHint, attrs: 'min="2000" max="2100" inputmode="numeric"' })}
                    </div>
                    ${textarea({ name: 'description', label: 'Description', value: edition.description || '', disabled: readOnly })}
                    ${heroBlock(edition)}
                    <div class="akd-aw-fields" data-hero-alt data-aw-optional ${edition.hero_image ? '' : 'hidden'}>
                        ${field({ name: 'hero_image_alt', label: 'Hero image description', value: edition.hero_image_alt || '',
                            disabled: readOnly, hint: 'Read by screen readers. Describe what the image shows.',
                            max: 200, attrs: 'autocomplete="off"' })}
                    </div>
                </section>

                <section class="akd-aw-section">
                    <h3 class="akd-aw-section__title">Eligibility</h3>
                    <p class="akd-aw-section__text">Anime released inside these dates can be made eligible for this edition.</p>
                    <div class="akd-aw-fields">
                        ${field({ name: 'eligibility_start', label: 'Eligible releases from', type: 'date',
                            value: edition.eligibility.start || '', disabled: lockedAfterStart, hint: lockHint })}
                        ${field({ name: 'eligibility_end', label: 'Eligible releases until', type: 'date',
                            value: edition.eligibility.end || '', disabled: lockedAfterStart })}
                    </div>
                </section>

                <section class="akd-aw-section">
                    <h3 class="akd-aw-section__title">Limits and reminders</h3>
                    <div class="akd-aw-fields">
                        ${field({ name: 'default_shortlist_size', label: 'Shortlist size per category', type: 'number',
                            value: edition.defaults.shortlist_size, disabled: lockedAfterStart,
                            hint: 'The most candidates a category can have. A category can override this.',
                            attrs: 'min="1" max="200" inputmode="numeric"' })}
                        ${field({ name: 'default_official_limit', label: 'Official nominees per category', type: 'number',
                            value: edition.defaults.official_limit, disabled: lockedAfterStart,
                            hint: 'How many reach the voting ballot. It cannot exceed the shortlist size.',
                            attrs: 'min="1" max="50" inputmode="numeric"' })}
                        ${field({ name: 'reminder_lead_hours', label: 'Reminder lead time (hours)', type: 'number',
                            value: edition.reminder_lead_hours, disabled: readOnly,
                            hint: 'How long before a period closes the reminder goes out.',
                            attrs: 'min="1" max="336" inputmode="numeric"' })}
                    </div>
                    ${radios({ name: 'periodic_email_days', label: 'Reminder emails repeat every',
                        value: edition.periodic_email_days, disabled: readOnly,
                        options: [['4', '4 days'], ['5', '5 days']] })}
                </section>

                <div class="akd-aw-actions">
                    <button type="submit" class="akd-admin-btn akd-admin-btn--primary" ${readOnly ? 'disabled' : ''}>Save changes</button>
                </div>
            </form>`;
    }

    function runoffForm(edition) {
        const locked = edition.read_only || !['coming_soon', 'nominations'].includes(edition.phase);
        const runoff = edition.runoff;

        return `
            <form class="akd-aw-form" data-form="runoff" novalidate>
                <section class="akd-aw-section">
                    <h3 class="akd-aw-section__title">Runoff rules</h3>
                    <p class="akd-aw-section__text">${runoff.confirmed
                        ? `Saved ${esc(fmtInstant(runoff.configured_at))}.`
                        : 'These are the defaults and are not confirmed yet. Voting cannot start until the runoff rules are saved.'}
                        ${locked && !edition.read_only ? ' They are locked once voting begins.' : ''}</p>
                    ${radios({ name: 'voter_scope', label: 'Who can vote in a runoff', value: runoff.voter_scope, disabled: locked,
                        options: [
                            ['all_members', 'Every member', 'Any member who can take part in the awards'],
                            ['original_voters', 'Only original voters', 'Members who voted in that category'],
                        ] })}
                    <div class="akd-aw-fields">
                        ${field({ name: 'duration_days', label: 'Runoff length (days)', type: 'number', value: runoff.duration_days ?? '',
                            disabled: locked, hint: 'Between 1 and 14 days, starting 06:00 UTC the day after it is started.',
                            attrs: 'min="1" max="14" inputmode="numeric"' })}
                    </div>
                    ${radios({ name: 'fallback_method', label: 'If a runoff ends in a tie', value: runoff.fallback_method, disabled: locked,
                        options: [['admin_selection', 'An administrator selects the winner', 'Recorded with a reason and confirmed']] })}
                </section>

                <div class="akd-aw-actions">
                    <button type="submit" class="akd-admin-btn akd-admin-btn--primary" ${locked ? 'disabled' : ''}>Save runoff rules</button>
                </div>
            </form>`;
    }

    function noEditionHtml() {
        const inactive = state.editions.filter((item) => !item.is_active && item.phase !== 'archived');

        return `
            <section class="akd-aw-card akd-aw-empty">
                <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-trophy"></i></span>
                <h2 class="akd-aw-empty__title">No active edition</h2>
                <p class="akd-aw-empty__text">Create the first edition to start setting up the awards.</p>
                <button type="button" class="akd-admin-btn akd-admin-btn--primary" data-action="create-edition">Create an edition</button>
            </section>
            ${inactive.length ? `
                <section class="akd-aw-card">
                    <div class="akd-aw-card__head"><h2 class="akd-aw-card__title">Editions that are not active</h2></div>
                    <ul class="akd-aw-history">
                        ${inactive.map((item) => `
                            <li class="akd-aw-history__row">
                                <span class="akd-aw-history__year">${esc(item.award_year)}</span>
                                <span class="akd-aw-history__phase">${esc(PHASES[item.phase] || item.phase)}</span>
                                <button type="button" class="akd-admin-btn" data-action="activate" data-id="${esc(item.id)}">Activate</button>
                            </li>`).join('')}
                    </ul>
                </section>` : ''}`;
    }

    function renderEdition() {
        const panel = panels.edition;
        const edition = state.edition;

        if (boot.loadError) {
            panel.innerHTML = `
                <section class="akd-aw-card akd-aw-empty" role="alert">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-circle-exclamation"></i></span>
                    <h2 class="akd-aw-empty__title">Couldn't load the edition</h2>
                    <p class="akd-aw-empty__text">Check your connection and try again.</p>
                    <button type="button" class="akd-admin-btn" data-action="reload">Try again</button>
                </section>`;
            return;
        }

        panel.innerHTML = edition === null
            ? noEditionHtml()
            : `${editionHead(edition)}
               ${edition.read_only ? note('This edition is read-only. Winners are published or it is archived.') : ''}
               ${editionForm(edition)}
               ${runoffForm(edition)}`;
    }

    // -------------------------------------------------------------------------
    // Periods tab
    // -------------------------------------------------------------------------
    function periodCard(edition, phase) {
        const window = edition.windows[phase];
        const label = phase === 'nominations' ? 'Nominations' : 'Voting';
        const editablePhases = phase === 'nominations' ? ['coming_soon', 'nominations'] : ['coming_soon', 'nominations', 'voting'];
        const phaseAllows = !edition.read_only && editablePhases.includes(edition.phase);

        // The same rules the server applies: an opened period keeps its first day and can only be extended,
        // and a closed one is locked. The voting period only locks once the edition is in the voting phase.
        const locks = window !== null && (phase === 'nominations' || edition.phase === 'voting');
        const closed = Boolean(window && (window.closed_early_at || window.state?.period === 'closed'));
        const opened = Boolean(window && new Date(window.opens_at).getTime() <= Date.now());
        const disabled = !phaseAllows || (locks && closed);
        const firstLocked = disabled || (locks && opened);

        let status = 'Not scheduled yet';

        if (window) {
            if (window.closed_early_at) status = `Closed early on ${fmtInstant(window.closed_early_at)}`;
            else if (window.state?.period === 'closed') status = 'Closed';
            else if (window.state?.period === 'scheduled') status = `Opens ${fmtInstant(window.opens_at)}`;
            else status = 'Open';
        }

        const hint = !phaseAllows
            ? 'This period can no longer be changed.'
            : locks && closed ? 'This period has closed and is locked.'
            : locks && opened ? 'This period is open. Its first day is fixed and it can only be extended.'
            : phase === 'voting' ? 'Voting must open after nominations close.' : 'Voting must open after this period closes.';

        return `
            <form class="akd-aw-section akd-aw-period" data-form="window" data-phase="${phase}" novalidate>
                <div class="akd-aw-card__head">
                    <h3 class="akd-aw-section__title">${label}</h3>
                    <span class="akd-aw-period__status">${esc(status)}</span>
                </div>
                <p class="akd-aw-section__text">${esc(hint)}</p>
                <div class="akd-aw-fields">
                    ${field({ prefix: `aw-${phase}`, name: 'first_day', label: 'First day', type: 'date',
                        value: window?.first_day || '', disabled: firstLocked })}
                    ${field({ prefix: `aw-${phase}`, name: 'last_day', label: 'Last day (included)', type: 'date',
                        value: window?.last_day || '', disabled,
                        attrs: locks && opened && window ? `min="${esc(window.last_day)}"` : '' })}
                </div>
                <p class="akd-aw-preview" data-preview aria-live="polite"></p>
                <div class="akd-aw-actions">
                    <button type="submit" class="akd-admin-btn akd-admin-btn--primary" ${disabled ? 'disabled' : ''}>Save ${label.toLowerCase()} period</button>
                </div>
            </form>`;
    }

    function updatePreview(form) {
        const preview = form.querySelector('[data-preview]');
        if (!preview) return;
        const first = form.elements.first_day?.value;
        const last = form.elements.last_day?.value;

        preview.textContent = first && last && last >= first
            ? `Opens ${fmtInstant(`${first}T06:00:00Z`)} and closes ${fmtInstant(`${nextDay(last)}T00:00:00Z`)}. Open every day from 06:00 to 24:00 UTC.`
            : '';
    }

    function renderPeriods() {
        const panel = panels.periods;
        const edition = state.edition;

        if (edition === null) {
            panel.innerHTML = `
                <section class="akd-aw-card akd-aw-empty">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-regular fa-calendar"></i></span>
                    <h2 class="akd-aw-empty__title">No active edition</h2>
                    <p class="akd-aw-empty__text">Create an edition first, then set its nominations and voting periods.</p>
                    <button type="button" class="akd-admin-btn" data-action="goto-edition">Go to Edition</button>
                </section>`;
            return;
        }

        panel.innerHTML = `
            ${editionHead(edition)}
            ${note('Each period runs from the first day at 06:00 UTC to the end of the last day, and is open every day from 06:00 to 24:00 UTC.')}
            ${periodCard(edition, 'nominations')}
            ${periodCard(edition, 'voting')}`;
        panel.querySelectorAll('form[data-form="window"]').forEach(updatePreview);
    }

    function renderAll() {
        renderEdition();
        renderPeriods();
        categories.render();
        catalogue.render();
        shortlists.render();
        refreshCounters(root);
    }

    // -------------------------------------------------------------------------
    // Saving
    // -------------------------------------------------------------------------
    async function refresh() {
        try {
            const result = await api(`${API}/editions`);
            state.editions = result.items || [];
            state.edition = state.editions.find((item) => item.is_active) || null;
            boot.loadError = false;
        } catch (err) {
            handleApiError(err, 'Could not refresh the page. Reload it to see the latest.');
        }

        renderAll();
    }

    // Returns the result on success, null otherwise (errors are already shown).
    async function save(form, button, url, method) {
        if (state.busy) return null;
        const body = collect(form); // read first, before the loading state can touch the form
        state.busy = true;
        clearErrors(form);
        setLoading(button, 'Saving...');

        try {
            const result = await api(url, { method, body });

            if (result.success === false) {
                showErrors(form, result);
                return null;
            }

            return result;
        } catch (err) {
            handleApiError(err, 'Could not save. Please try again.');
            return null;
        } finally {
            state.busy = false;
            clearLoading(button);
        }
    }

    root.addEventListener('submit', async (event) => {
        const form = event.target.closest('form[data-form]');
        if (!form || !state.edition) return;
        event.preventDefault();
        const button = form.querySelector('[type="submit"]');
        const base = `${API}/editions/${state.edition.id}`;
        let result = null;
        let message = 'Saved.';

        if (form.dataset.form === 'edition') {
            result = await save(form, button, base, 'PUT');
            message = 'Edition saved.';
        } else if (form.dataset.form === 'runoff') {
            result = await save(form, button, `${base}/runoff`, 'PUT');
            message = 'Runoff rules saved.';
        } else if (form.dataset.form === 'window') {
            result = await save(form, button, `${base}/windows/${form.dataset.phase}`, 'PUT');
            message = 'Period saved.';
        }

        if (!result) return;
        success(result.message || message);
        await refresh();
    });

    root.addEventListener('input', (event) => {
        const form = event.target.closest('form[data-form="window"]');
        if (form) updatePreview(form);
    });

    // -------------------------------------------------------------------------
    // Hero image (uploads at once; only the image block is redrawn, so unsaved text in the form survives)
    // -------------------------------------------------------------------------
    function adopt(edition) {
        state.editions = state.editions.map((item) => (item.id === edition.id ? edition : item));
        if (state.edition?.id === edition.id) state.edition = edition;
    }

    function applyHero(edition) {
        const form = panels.edition.querySelector('form[data-form="edition"]');
        const holder = form?.querySelector('[data-field="hero_image"]');

        if (!holder) {
            renderAll();
            return;
        }

        holder.outerHTML = heroBlock(edition);
        const alt = form.querySelector('[data-hero-alt]');
        if (alt) alt.hidden = !edition.hero_image;
    }

    async function uploadHero(file, holder) {
        if (state.busy || !state.edition) return;
        state.busy = true;
        const button = holder.querySelector('[data-action="hero-choose"]');
        setLoading(button, 'Uploading...');

        try {
            const body = new FormData();
            body.set('image', file);
            const result = await api(`${API}/editions/${state.edition.id}/hero`, { method: 'POST', body });

            if (result.success === false) {
                setFieldError(holder, result.errors?.hero_image || result.message || 'Could not upload the image.');
                return;
            }

            adopt(result.edition);
            applyHero(result.edition);
            success(result.message || 'Hero image saved.');
        } catch (err) {
            handleApiError(err, 'Could not upload the image.');
        } finally {
            state.busy = false;
            clearLoading(button);
        }
    }

    async function removeHero(button) {
        if (state.busy || !state.edition) return;
        state.busy = true;
        setLoading(button, 'Removing...');

        try {
            const result = await api(`${API}/editions/${state.edition.id}/hero`, { method: 'DELETE', body: {} });

            if (result.success === false) {
                notifyError(result.message || 'Could not remove the image.');
                return;
            }

            adopt(result.edition);
            applyHero(result.edition);
            success(result.message || 'Hero image removed.');
        } catch (err) {
            handleApiError(err, 'Could not remove the image.');
        } finally {
            state.busy = false;
            clearLoading(button);
        }
    }

    root.addEventListener('change', (event) => {
        const input = event.target.closest('[data-hero-input]');
        if (!input) return;
        const file = input.files?.[0];
        const holder = input.closest('[data-field="hero_image"]');
        input.value = '';
        if (!file || !holder) return;
        clearFieldError(holder);

        if (!IMAGE_TYPES.includes(file.type)) {
            setFieldError(holder, 'Please choose a PNG, JPG or WebP image.');
            return;
        }

        if (file.size > IMAGE_MAX_BYTES) {
            setFieldError(holder, 'Image must not exceed 5MB.');
            return;
        }

        uploadHero(file, holder);
    });

    // -------------------------------------------------------------------------
    // Create and activate
    // -------------------------------------------------------------------------
    function openCreateModal() {
        if (state.busy) return;

        const template = document.createElement('template');
        template.innerHTML = `
            <form class="akd-aw-form" id="awCreateForm" novalidate>
                ${field({ prefix: 'awc', name: 'award_year', label: 'Award year', type: 'number', value: boot.defaultYear,
                    attrs: 'min="2000" max="2100" inputmode="numeric"' })}
                ${field({ prefix: 'awc', name: 'eligibility_start', label: 'Eligible releases from', type: 'date',
                    hint: 'Optional now, but needed before anime can be made eligible.' })}
                ${field({ prefix: 'awc', name: 'eligibility_end', label: 'Eligible releases until', type: 'date' })}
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
        saveBtn.textContent = 'Create edition';
        const footer = document.createDocumentFragment();
        footer.append(cancelBtn, saveBtn);

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const result = await save(form, saveBtn, `${API}/editions`, 'POST');
            if (!result) return;
            success(result.message || 'Edition created.');
            await modal.close();
            await refresh();
        });

        modal.open({
            title: 'Create an edition',
            subtitle: 'The first edition becomes the active one. You set everything else afterwards.',
            content: form,
            footer,
            size: 'sm',
            className: 'akd-aw-modal',
            initialFocus: form.querySelector('input'),
        });
    }

    async function activate(id, button) {
        if (state.busy || !id) return;
        state.busy = true;
        setLoading(button, 'Activating...');

        try {
            const result = await api(`${API}/editions/${id}/activate`, { method: 'POST', body: {} });

            if (result.success === false) {
                notifyError(result.message || 'Could not activate the edition.');
                return;
            }

            success(result.message || 'Edition activated.');
            state.busy = false;
            await refresh();
        } catch (err) {
            handleApiError(err, 'Could not activate the edition.');
        } finally {
            state.busy = false;
            clearLoading(button);
        }
    }

    root.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-action]');
        if (!trigger || !root.contains(trigger)) return;

        switch (trigger.dataset.action) {
            case 'create-edition':
                openCreateModal();
                break;
            case 'activate':
                activate(Number(trigger.dataset.id), trigger);
                break;
            case 'goto-edition':
                setTab('edition');
                break;
            case 'reload':
                location.reload();
                break;
            case 'hero-choose':
                trigger.closest('[data-field="hero_image"]')?.querySelector('[data-hero-input]')?.click();
                break;
            case 'hero-remove':
                removeHero(trigger);
                break;
            default:
                break;
        }
    });

    // -------------------------------------------------------------------------
    // Start
    // -------------------------------------------------------------------------
    watchCounters(root);
    renderAll();
    setTab(panels[location.hash.slice(1)] ? location.hash.slice(1) : 'edition');
}