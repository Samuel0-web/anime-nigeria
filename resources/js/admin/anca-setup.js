// resources/js/admin/anca-setup.js
// Community Awards > Setup. The server enforces every rule; the browser only mirrors them.
import { handleApiError } from '../modules/api';
import { success, error as notifyError } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useModal } from '../modules/modal';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { refreshCounters, watchCounters } from './char-counter';
import { clearErrors, collect, esc, field, fmtDay, fmtInstant, note, showErrors, textarea } from './anaa-ui';
import { call, details, emptyCard } from './anca-shared';
import { initAncaCategories } from './anca-categories';

const PERIODS = {
    nominations: {
        label: 'Nominations',
        phases: ['coming_soon', 'nominations'],
        hours: 'Open continuously between those times.',
    },
    voting: {
        label: 'Voting',
        phases: ['coming_soon', 'nominations', 'nomination_review', 'voting'],
        hours: 'Open every day from 06:00 to 24:00 UTC.',
    },
};

function nextDay(ymd) {
    const date = new Date(`${ymd}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + 1);
    return date.toISOString().slice(0, 10);
}

function badgeFor(edition) {
    const period = edition.periods[edition.phase];

    if (period) {
        if (period.state.period === 'closed') return ['Closed, awaiting review', 'attention'];
        if (period.state.period === 'scheduled') return ['Scheduled', ''];
        return ['Open', 'live'];
    }

    if (['nomination_review', 'results_review'].includes(edition.phase)) return ['Awaiting review', 'attention'];
    if (edition.phase === 'winners') return ['Published', 'done'];
    return null;
}

function editionHead(edition) {
    const badge = badgeFor(edition);

    return `
        <div class="akd-aw-head">
            <div>
                <h2 class="akd-aw-head__title">${esc(edition.award_year)} edition</h2>
                <p class="akd-aw-head__meta">${esc(edition.phase_label)}</p>
            </div>
            ${badge ? `<div class="akd-aw-head__badges">
                <span class="akd-aw-badge${badge[1] ? ` akd-aw-badge--${badge[1]}` : ''}">${esc(badge[0])}</span>
            </div>` : ''}
        </div>`;
}

export function initAncaSetup() {
    const root = document.getElementById('akdAncaSetup');
    const dataEl = document.getElementById('akdAncaSetupData');
    if (!root || !dataEl) return;

    const boot = JSON.parse(dataEl.textContent || '{}');
    const modal = useModal();
    const confirmDialog = useConfirmDialog();
    const state = {
        edition: boot.edition || null,
        canManage: Boolean(boot.canManage),
        loadError: Boolean(boot.loadError),
        busy: false,
        checkSeq: 0,
    };

    const panels = {};
    root.querySelectorAll('[data-aw-panel]').forEach((panel) => { panels[panel.dataset.awPanel] = panel; });
    const tabs = Array.from(root.querySelectorAll('[data-aw-tab]'));

    const editable = () => state.canManage && Boolean(state.edition) && !state.edition.read_only;

    const categories = initAncaCategories({
        panel: panels.categories,
        boot,
        modal,
        confirmDialog,
        getEdition: () => state.edition,
        canManage: () => state.canManage,
        onChange: () => loadChecklist(),
    });

    function accessNote() {
        if (!state.canManage) return note('You have read-only access. Only administrators can change the setup.');
        return state.edition?.read_only ? note('This edition is read-only.') : '';
    }

    // ---- Tabs ---------------------------------------------------------------
    function setTab(name, { focus = false } = {}) {
        if (!panels[name]) return;

        tabs.forEach((button) => {
            const active = button.dataset.awTab === name;
            button.setAttribute('aria-selected', String(active));
            button.tabIndex = active ? 0 : -1;
            if (active && focus) button.focus();
        });

        Object.entries(panels).forEach(([key, panel]) => { panel.hidden = key !== name; });
        history.replaceState(null, '', name === 'edition' ? location.pathname : `#${name}`);
    }

    tabs.forEach((button, index) => {
        button.addEventListener('click', () => setTab(button.dataset.awTab));
        button.addEventListener('keydown', (event) => {
            const moves = { ArrowRight: index + 1, ArrowLeft: index - 1, Home: 0, End: tabs.length - 1 };
            if (!(event.key in moves)) return;
            event.preventDefault();
            setTab(tabs[(moves[event.key] + tabs.length) % tabs.length].dataset.awTab, { focus: true });
        });
    });

    // ---- Edition tab --------------------------------------------------------
    function editionForm(edition) {
        const locked = edition.phase !== 'coming_soon';

        return `
            <form class="akd-aw-form" data-form="edition" novalidate>
                <section class="akd-aw-section">
                    <h3 class="akd-aw-section__title">Basics</h3>
                    <div class="akd-aw-fields">
                        ${field({ prefix: 'anca', name: 'award_year', label: 'Award year', type: 'number',
                            value: edition.award_year, disabled: locked,
                            hint: locked ? 'Locked once nominations have opened.' : '',
                            attrs: 'min="2000" max="2100" inputmode="numeric"' })}
                        ${field({ prefix: 'anca', name: 'winners_announce_on', label: 'Winners announcement date',
                            type: 'date', value: edition.winners_announce_on || '' })}
                    </div>
                    ${textarea({ prefix: 'anca', name: 'description', label: 'Description', value: edition.description || '' })}
                </section>
                <div class="akd-aw-actions">
                    <button type="submit" class="akd-admin-btn akd-admin-btn--primary">Save changes</button>
                </div>
            </form>`;
    }

    function editionDetails(edition) {
        return `
            <section class="akd-aw-section">
                <h3 class="akd-aw-section__title">Basics</h3>
                ${details([
                    ['Award year', String(edition.award_year)],
                    ['Winners announcement date', fmtDay(edition.winners_announce_on)],
                    ['Description', edition.description, true],
                ])}
            </section>`;
    }

    function renderEdition() {
        const panel = panels.edition;
        const edition = state.edition;

        if (state.loadError) {
            panel.innerHTML = emptyCard('fa-circle-exclamation', "Couldn't load the edition", 'Check your connection and try again.',
                '<button type="button" class="akd-admin-btn" data-action="reload">Try again</button>');
            return;
        }

        if (!edition) {
            panel.innerHTML = emptyCard('fa-award', 'No Community Awards edition',
                state.canManage ? 'Create an edition to start setting up.' : 'An administrator has not created an edition yet.',
                state.canManage
                    ? '<button type="button" class="akd-admin-btn akd-admin-btn--primary" data-action="create-edition">Create an edition</button>'
                    : '');
            return;
        }

        const canStart = editable() && edition.phase === 'coming_soon';

        panel.innerHTML = `
            ${editionHead(edition)}
            ${accessNote()}
            ${editable() ? editionForm(edition) : editionDetails(edition)}
            ${canStart ? `
                <section class="akd-aw-section" data-start>
                    <h3 class="akd-aw-section__title">Open nominations</h3>
                    <p class="akd-aw-section__text">Every item must pass first.</p>
                    <div data-checklist><p class="akd-aw-section__text">Checking...</p></div>
                    <div class="akd-aw-actions">
                        <button type="button" class="akd-admin-btn akd-admin-btn--primary" data-action="start-nominations" disabled>Start nominations</button>
                    </div>
                </section>` : ''}`;

        if (canStart) loadChecklist();
    }

    async function loadChecklist() {
        const section = panels.edition.querySelector('[data-start]');
        if (!section || !state.edition) return;

        const token = ++state.checkSeq;
        const holder = section.querySelector('[data-checklist]');
        const button = section.querySelector('[data-action="start-nominations"]');
        button.disabled = true;

        try {
            const result = await call(`/editions/${state.edition.id}/checklist`);
            if (token !== state.checkSeq) return;
            if (result.success === false) throw new Error('Checklist failed');

            holder.innerHTML = `
                <ul class="akd-aw-checklist">
                    ${result.items.map((item) => `
                        <li class="${item.passed ? 'is-pass' : 'is-fail'}">
                            <i class="fa-solid ${item.passed ? 'fa-circle-check' : 'fa-circle-xmark'}" aria-hidden="true"></i>
                            <span>${esc(item.label)}<span class="visually-hidden">: ${item.passed ? 'passed' : 'not passed'}</span>
                                ${item.detail ? `<span class="akd-aw-checklist__detail">${esc(item.detail)}</span>` : ''}
                            </span>
                        </li>`).join('')}
                </ul>`;
            button.disabled = !result.ready;
        } catch {
            if (token === state.checkSeq) {
                holder.innerHTML = '<p class="akd-aw-section__text">Could not load the checklist. Reload the page to try again.</p>';
            }
        }
    }

    // ---- Periods tab --------------------------------------------------------
    function periodStatus(period) {
        if (!period) return 'Not scheduled yet';
        if (period.closed_early_at) return `Closed early on ${fmtInstant(period.closed_early_at)}`;
        if (period.state.period === 'closed') return 'Closed';
        if (period.state.period === 'scheduled') return `Opens ${fmtInstant(period.opens_at)}`;
        return 'Open';
    }

    function periodDetails(edition, kind) {
        const period = edition.periods[kind];

        return `
            <section class="akd-aw-section">
                <div class="akd-aw-card__head">
                    <h3 class="akd-aw-section__title">${PERIODS[kind].label}</h3>
                    <span class="akd-aw-period__status">${esc(periodStatus(period))}</span>
                </div>
                ${details([
                    ['First day', fmtDay(period?.first_day)],
                    ['Last day (included)', fmtDay(period?.last_day)],
                    ['Opens', fmtInstant(period?.opens_at)],
                    ['Closes', fmtInstant(period?.closes_at)],
                ])}
            </section>`;
    }

    function periodForm(edition, kind) {
        const meta = PERIODS[kind];
        const period = edition.periods[kind];
        const phaseAllows = meta.phases.includes(edition.phase);
        const locks = Boolean(period) && (kind === 'nominations' || edition.phase === 'voting');
        const closed = Boolean(period && (period.closed_early_at || period.state.period === 'closed'));
        const opened = Boolean(period && new Date(period.opens_at).getTime() <= Date.now());
        const disabled = !phaseAllows || (locks && closed);

        let hint = kind === 'voting' ? 'Voting must open after nominations close.' : 'Voting must open after this period closes.';
        if (!phaseAllows) hint = 'This period can no longer be changed.';
        else if (locks && closed) hint = 'This period has closed and is locked.';
        else if (locks && opened) hint = 'This period is open. Its first day is fixed and it can only be extended.';

        return `
            <form class="akd-aw-section akd-aw-period" data-form="period" data-kind="${kind}" novalidate>
                <div class="akd-aw-card__head">
                    <h3 class="akd-aw-section__title">${meta.label}</h3>
                    <span class="akd-aw-period__status">${esc(periodStatus(period))}</span>
                </div>
                <p class="akd-aw-section__text">${esc(hint)}</p>
                <div class="akd-aw-fields">
                    ${field({ prefix: `anca-${kind}`, name: 'first_day', label: 'First day', type: 'date',
                        value: period?.first_day || '', disabled: disabled || (locks && opened) })}
                    ${field({ prefix: `anca-${kind}`, name: 'last_day', label: 'Last day (included)', type: 'date',
                        value: period?.last_day || '', disabled })}
                </div>
                <p class="akd-aw-preview" data-preview aria-live="polite"></p>
                <div class="akd-aw-actions">
                    <button type="submit" class="akd-admin-btn akd-admin-btn--primary" ${disabled ? 'disabled' : ''}>Save ${meta.label.toLowerCase()} period</button>
                </div>
            </form>`;
    }

    function updatePreview(form) {
        const preview = form.querySelector('[data-preview]');
        const first = form.elements.first_day.value;
        const last = form.elements.last_day.value;

        preview.textContent = first && last && last >= first
            ? `Opens ${fmtInstant(`${first}T06:00:00Z`)} and closes ${fmtInstant(`${nextDay(last)}T00:00:00Z`)}. ${PERIODS[form.dataset.kind].hours}`
            : '';
    }

    function renderPeriods() {
        const panel = panels.periods;
        const edition = state.edition;

        if (!edition) {
            panel.innerHTML = emptyCard('fa-calendar', 'No Community Awards edition', 'Periods are set once an edition exists.',
                '<button type="button" class="akd-admin-btn" data-action="goto-edition">Go to Edition</button>');
            return;
        }

        const build = editable() ? periodForm : periodDetails;
        panel.innerHTML = `
            ${editionHead(edition)}
            ${accessNote()}
            ${build(edition, 'nominations')}
            ${build(edition, 'voting')}`;
        panel.querySelectorAll('form[data-form="period"]').forEach(updatePreview);
    }

    function renderAll() {
        renderEdition();
        renderPeriods();
        categories.render();
        refreshCounters(root);
    }

    // ---- Saving -------------------------------------------------------------
    async function refresh() {
        try {
            const result = await call('/editions');
            if (result.success === false) throw new Error('Refresh failed');
            state.canManage = Boolean(result.can_manage);
            state.edition = (result.items || []).find((item) => item.is_active) || null;
            state.loadError = false;
        } catch (err) {
            handleApiError(err, 'Could not refresh the page. Reload it to see the latest.');
        }

        renderAll();
    }

    async function save(form, button, path, method, body) {
        if (state.busy) return null;
        state.busy = true;
        clearErrors(form);
        setLoading(button, 'Saving...');

        try {
            const result = await call(path, { method, body });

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

        const base = `/editions/${state.edition.id}`;
        const isPeriod = form.dataset.form === 'period';
        // The server needs both days, including a locked first day.
        const body = isPeriod
            ? { first_day: form.elements.first_day.value, last_day: form.elements.last_day.value }
            : collect(form);

        const result = await save(form, form.querySelector('[type="submit"]'),
            isPeriod ? `${base}/periods/${form.dataset.kind}` : base, 'PUT', body);

        if (!result) return;
        success(result.message || 'Saved.');
        await refresh();
    });

    root.addEventListener('input', (event) => {
        const form = event.target.closest('form[data-form="period"]');
        if (form) updatePreview(form);
    });

    // ---- Create and start ---------------------------------------------------
    function openCreateModal() {
        if (state.busy || !state.canManage) return;

        const template = document.createElement('template');
        template.innerHTML = `
            <form class="akd-aw-form" id="ancaCreateForm" novalidate>
                ${field({ prefix: 'ancac', name: 'award_year', label: 'Award year', type: 'number', value: boot.defaultYear,
                    attrs: 'min="2000" max="2100" inputmode="numeric"' })}
                ${field({ prefix: 'ancac', name: 'winners_announce_on', label: 'Winners announcement date', type: 'date',
                    hint: 'Optional. You can set it later.' })}
            </form>`;

        const form = template.content.firstElementChild;
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'akd-admin-btn';
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', () => modal.close());
        const submit = document.createElement('button');
        submit.type = 'submit';
        submit.setAttribute('form', form.id);
        submit.className = 'akd-admin-btn akd-admin-btn--primary';
        submit.textContent = 'Create edition';
        const footer = document.createDocumentFragment();
        footer.append(cancel, submit);

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const result = await save(form, submit, '/editions', 'POST', collect(form));
            if (!result) return;
            success(result.message || 'Edition created.');
            await modal.close();
            await refresh();
        });

        modal.open({
            title: 'Create an edition',
            subtitle: 'You set the periods and categories afterwards.',
            content: form,
            footer,
            size: 'sm',
            className: 'akd-aw-modal',
            initialFocus: form.querySelector('input'),
        });
    }

    async function startNominations(button) {
        if (state.busy || !editable()) return;

        const confirmed = await confirmDialog.ask({
            title: 'Start nominations?',
            message: "Categories can no longer be added or deleted, and who can be nominated is locked. This can't be undone.",
            confirmLabel: 'Start nominations',
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed) return;
        state.busy = true;
        setLoading(button, 'Starting...');

        try {
            const result = await call(`/editions/${state.edition.id}/start-nominations`, { method: 'POST', body: {} });

            if (result.success === false) notifyError(result.message || 'Could not start nominations.');
            else success(result.message || 'Nominations started.');
        } catch (err) {
            handleApiError(err, 'Could not start nominations.');
        } finally {
            state.busy = false;
            clearLoading(button);
        }

        await refresh();
    }

    root.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-action]');
        if (!trigger) return;

        switch (trigger.dataset.action) {
            case 'create-edition':
                openCreateModal();
                break;
            case 'start-nominations':
                startNominations(trigger);
                break;
            case 'goto-edition':
                setTab('edition');
                break;
            case 'reload':
                location.reload();
                break;
            default:
                break;
        }
    });

    watchCounters(root);
    renderAll();
    setTab(panels[location.hash.slice(1)] ? location.hash.slice(1) : 'edition');
}