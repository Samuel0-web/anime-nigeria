// resources/js/admin/anaa-shortlists.js
// Anime Awards > Setup > Shortlists: the candidates of every category, an add-candidates picker, publish and
// unpublish, and the Start nominations action with its readiness checklist.
//
// Every rule is enforced by the server: candidates only change in Coming soon while the shortlist is not
// published, a category has a minimum and maximum, and starting nominations follows the checklist. The browser
// only disables what the server would refuse and shows its messages. Toast messages never include
// user-entered text; titles only ever go through escapeHtml or textContent.

import { api, handleApiError } from '../modules/api';
import { success, error as notifyError } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { esc, fmtInstant, note } from './anaa-ui';
import { TYPE_LABELS, VALUE_LABELS } from './anaa-entry-form';

const API = '/admin/api/anaa';
const PAGE = 25;
const SEARCH_DELAY = 300;

const label = (value) => VALUE_LABELS[value] || value;

// A short line about an entry (works for catalogue entries and shortlist candidates).
function describe(item) {
    const a = item.attributes || {};
    let detail = [];

    switch (item.entry_type) {
        case 'anime': detail = [a.studio, a.format]; break;
        case 'character': detail = [a.gender && label(a.gender), a.role && label(a.role)]; break;
        case 'openingEnding': detail = [a.kind && label(a.kind), a.artist]; break;
        case 'fight': detail = [a.kind && label(a.kind)]; break;
        default: break;
    }

    return [item.parent_title ? `From ${item.parent_title}` : '', TYPE_LABELS[item.entry_type] || item.entry_type, ...detail]
        .filter(Boolean).join(' · ');
}

const thumb = (item) => (item.image_url
    ? `<img src="${esc(item.image_url)}" alt="" loading="lazy" decoding="async">`
    : '<i class="fa-regular fa-image" aria-hidden="true"></i>');

export function initAnaaShortlists({ panel, modal, getEdition, refreshEdition }) {
    const confirmDialog = useConfirmDialog();
    const state = {
        data: null, checklist: null, loaded: false, loadedFor: null, loading: false, error: false, busy: false, seq: 0,
        open: new Set(),
    };

    const edition = () => getEdition();
    const canEdit = () => {
        const e = edition();
        return Boolean(e) && !e.read_only && e.phase === 'coming_soon';
    };

    // =========================================================================
    // Rendering
    // =========================================================================
    function candidateRow(candidate, categoryId, editable) {
        return `
            <li class="akd-aw-cand" data-entry="${candidate.entry_id}">
                <span class="akd-aw-cand__thumb">${thumb(candidate)}</span>
                <div class="akd-aw-cand__main">
                    <span class="akd-aw-cand__title">${esc(candidate.title)}</span>
                    <p class="akd-aw-cand__sub">${esc(describe(candidate))}</p>
                </div>
                ${candidate.is_new ? '<span class="akd-aw-badge akd-aw-badge--done">New</span>' : ''}
                ${editable ? `
                    <button type="button" class="akd-aw-iconbtn akd-aw-iconbtn--danger" data-sl="remove"
                        data-category="${categoryId}" data-entry-id="${candidate.entry_id}"
                        aria-label="Remove ${esc(candidate.title)} from the shortlist" title="Remove">
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                    </button>` : ''}
            </li>`;
    }

    function categoryHtml(entry, editable) {
        const c = entry.category;
        const short = entry.count < entry.minimum;
        const tone = !c.is_active ? '' : (short ? ' akd-aw-badge--attention' : ' akd-aw-badge--live');
        const full = entry.count >= entry.maximum;

        return `
            <details class="akd-aw-slcat" data-cat="${c.id}" ${state.open.has(c.id) ? 'open' : ''}>
                <summary>
                    <i class="fa-solid fa-chevron-right akd-aw-slcat__chevron" aria-hidden="true"></i>
                    <span class="akd-aw-slcat__name">${esc(c.name)}</span>
                    <span class="akd-aw-slcat__type">${esc(TYPE_LABELS[c.entry_type] || c.entry_type)}</span>
                    ${c.is_active ? '' : '<span class="akd-aw-pill">Inactive</span>'}
                    <span class="akd-aw-badge${tone}">${entry.count} of ${entry.minimum} to ${entry.maximum}</span>
                </summary>
                <div class="akd-aw-slcat__body">
                    ${!c.is_active ? '<p class="akd-aw-section__text">This category is inactive, so it is left out of the shortlist.</p>' : ''}
                    ${entry.candidates.length
                        ? `<ul class="akd-aw-cands">${entry.candidates.map((candidate) => candidateRow(candidate, c.id, editable)).join('')}</ul>`
                        : '<p class="akd-aw-section__text">No candidates yet.</p>'}
                    ${editable && c.is_active ? `
                        <div class="akd-aw-actions">
                            <button type="button" class="akd-admin-btn" data-sl="add" data-category="${c.id}" ${full ? 'disabled' : ''}>
                                <i class="fa-solid fa-plus" aria-hidden="true"></i> Add candidates
                            </button>
                            ${full ? '<span class="akd-aw-section__text">This category is full.</span>' : ''}
                        </div>` : ''}
                </div>
            </details>`;
    }

    function startPanel() {
        const e = edition();
        if (!e || e.read_only || e.phase !== 'coming_soon') return '';
        const list = state.checklist;

        return `
            <section class="akd-aw-section" aria-labelledby="awStartTitle">
                <h3 class="akd-aw-section__title" id="awStartTitle">Open nominations</h3>
                <p class="akd-aw-section__text">Every check below must pass first. Starting nominations cannot be undone.</p>
                ${list ? `
                    <ul class="akd-aw-checklist">
                        ${list.items.map((item) => `
                            <li class="${item.passed ? 'is-pass' : 'is-fail'}">
                                <i class="fa-solid ${item.passed ? 'fa-circle-check' : 'fa-circle-exclamation'}" aria-hidden="true"></i>
                                <span>${esc(item.label)}${item.detail ? `<span class="akd-aw-checklist__detail">${esc(item.detail)}</span>` : ''}</span>
                            </li>`).join('')}
                    </ul>` : ''}
                <div class="akd-aw-actions">
                    <button type="button" class="akd-admin-btn akd-admin-btn--primary" data-sl="start" ${list?.ready ? '' : 'disabled'}>Start nominations</button>
                </div>
            </section>`;
    }

    function render() {
        const e = edition();

        if (!e) {
            panel.innerHTML = `
                <section class="akd-aw-card akd-aw-empty">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-list-check"></i></span>
                    <h2 class="akd-aw-empty__title">No active edition</h2>
                    <p class="akd-aw-empty__text">Create an edition and its categories first.</p>
                    <button type="button" class="akd-admin-btn" data-action="goto-edition">Go to Edition</button>
                </section>`;
            return;
        }

        if (state.loadedFor !== e.id) state.loaded = false;

        if (state.error) {
            panel.innerHTML = `
                <section class="akd-aw-card akd-aw-empty" role="alert">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-circle-exclamation"></i></span>
                    <h2 class="akd-aw-empty__title">Couldn't load the shortlists</h2>
                    <p class="akd-aw-empty__text">Check your connection and try again.</p>
                    <button type="button" class="akd-admin-btn" data-sl="retry">Try again</button>
                </section>`;
            return;
        }

        if (!state.loaded || !state.data) {
            panel.innerHTML = '<section class="akd-aw-card akd-aw-empty"><p class="akd-aw-empty__text">Loading the shortlists...</p></section>';
            return;
        }

        const data = state.data;
        const editable = canEdit() && !data.locked;
        const phaseOk = canEdit();

        panel.innerHTML = `
            <div class="akd-aw-head">
                <div>
                    <h2 class="akd-aw-head__title">Shortlists</h2>
                    <p class="akd-aw-head__meta">${data.published ? `Published ${esc(fmtInstant(data.published_at))}` : 'Draft: not published'}</p>
                </div>
                <div class="akd-aw-head__badges">
                    ${phaseOk ? (data.published
                        ? '<button type="button" class="akd-admin-btn" data-sl="unpublish">Unpublish</button>'
                        : '<button type="button" class="akd-admin-btn akd-admin-btn--primary" data-sl="publish">Publish shortlist</button>') : ''}
                </div>
            </div>
            ${!phaseOk ? note('Nominations have opened, so the shortlists are locked.')
                : data.published ? note('The shortlist is published and locked. Unpublish it to make changes.') : ''}
            ${startPanel()}
            ${data.categories.length
                ? `<div class="akd-aw-slcats">${data.categories.map((entry) => categoryHtml(entry, editable)).join('')}</div>`
                : `<section class="akd-aw-card akd-aw-empty">
                        <h2 class="akd-aw-empty__title">No categories yet</h2>
                        <p class="akd-aw-empty__text">Add categories first, then build their shortlists here.</p>
                   </section>`}`;
    }

    // =========================================================================
    // Loading (every time the tab is opened, so it never shows stale candidates)
    // =========================================================================
    async function load() {
        const e = edition();
        if (!e) return;
        const token = ++state.seq;
        state.error = false;
        if (!state.loaded) { state.loading = true; render(); }

        try {
            const [list, checklist] = await Promise.all([
                api(`${API}/editions/${e.id}/shortlist`),
                e.phase === 'coming_soon' && !e.read_only ? api(`${API}/editions/${e.id}/checklist`) : Promise.resolve(null),
            ]);

            if (token !== state.seq) return;
            if (list.success === false) throw new Error(list.message || 'Request failed');

            state.data = list;
            state.checklist = checklist && checklist.success !== false ? checklist : null;
            state.loaded = true;
            state.loadedFor = e.id;
        } catch (err) {
            if (token !== state.seq) return;
            state.error = true;
        } finally {
            if (token === state.seq) {
                state.loading = false;
                render();
            }
        }
    }

    const show = () => load();

    // =========================================================================
    // Actions
    // =========================================================================
    function showIssues(result, title) {
        const names = new Map((state.data?.categories || []).map((entry) => [entry.category.slug, entry.category.name]));
        const entries = Object.entries(result.errors || {});

        if (!entries.length) {
            notifyError(result.message || 'That could not be done.');
            return;
        }

        const list = document.createElement('ul');
        list.className = 'akd-aw-errorlist';

        entries.forEach(([key, message]) => {
            const li = document.createElement('li');
            const strong = document.createElement('strong');
            strong.textContent = names.get(key) || (key === 'edition' ? 'Edition' : key);
            const text = document.createElement('span');
            text.textContent = message;
            li.append(strong, text);
            list.appendChild(li);
        });

        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'akd-admin-btn';
        close.textContent = 'Close';
        close.addEventListener('click', () => modal.close());
        const footer = document.createDocumentFragment();
        footer.append(close);

        modal.open({ title, subtitle: result.message || '', content: list, footer, size: 'sm', className: 'akd-aw-modal' });
    }

    async function publishToggle(publish, button) {
        const e = edition();
        if (!e || state.busy) return;

        const confirmed = await confirmDialog.ask({
            title: publish ? 'Publish the shortlist?' : 'Unpublish the shortlist?',
            message: publish
                ? 'Publishing locks the shortlist. You can unpublish it again until nominations open.'
                : 'The shortlist becomes editable again and is no longer published.',
            confirmLabel: publish ? 'Publish' : 'Unpublish',
            cancelLabel: 'Cancel',
            destructive: false,
        });

        if (!confirmed) return;
        state.busy = true;
        setLoading(button, publish ? 'Publishing...' : 'Unpublishing...');

        try {
            const result = await api(`${API}/editions/${e.id}/shortlist/${publish ? 'publish' : 'unpublish'}`, { method: 'POST', body: {} });

            if (result.success === false) {
                showIssues(result, publish ? 'The shortlist is not ready' : 'Could not unpublish');
                return;
            }

            success(result.message || (publish ? 'Shortlist published.' : 'Shortlist unpublished.'));
            state.busy = false;
            await load();
        } catch (err) {
            handleApiError(err, 'Could not update the shortlist.');
        } finally {
            state.busy = false;
            clearLoading(button);
        }
    }

    async function startNominations(button) {
        const e = edition();
        if (!e || state.busy || !state.checklist?.ready) return;

        const confirmed = await confirmDialog.ask({
            title: 'Start nominations?',
            message: 'Members will be able to nominate from the published shortlist. The year, eligibility dates, shortlist sizes and category structure are locked from this point, and this cannot be undone.',
            confirmLabel: 'Start nominations',
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed) return;
        state.busy = true;
        setLoading(button, 'Starting...');

        try {
            const result = await api(`${API}/editions/${e.id}/start-nominations`, { method: 'POST', body: {} });

            if (result.success === false) {
                if (Array.isArray(result.checklist)) state.checklist = { ready: false, items: result.checklist };
                notifyError(result.message || 'Nominations could not be started.');
                render();
                return;
            }

            success(result.message || 'Nominations are open.');
            state.busy = false;
            await refreshEdition();
            await load();
        } catch (err) {
            handleApiError(err, 'Could not start nominations.');
        } finally {
            state.busy = false;
            clearLoading(button);
        }
    }

    async function removeCandidate(categoryId, entryId, button) {
        if (state.busy) return;
        state.busy = true;
        button.disabled = true;

        try {
            const result = await api(`${API}/categories/${categoryId}/shortlist`, { method: 'DELETE', body: { entry_ids: [entryId] } });

            if (result.success === false) {
                notifyError(result.message || 'Could not remove the candidate.');
                button.disabled = false;
                return;
            }

            success(result.message || 'Candidate removed.');
            state.busy = false;
            await load();
        } catch (err) {
            handleApiError(err, 'Could not remove the candidate.');
            button.disabled = false;
        } finally {
            state.busy = false;
        }
    }

    // =========================================================================
    // The add-candidates picker
    // =========================================================================
    function openPicker(entry) {
        const e = edition();
        if (!e || state.busy) return;

        const category = entry.category;
        const remaining = Math.max(0, entry.maximum - entry.count);
        const local = { items: [], total: 0, hasMore: false, q: '', loading: false, seq: 0, adding: false, selected: new Set() };
        let searchTimer = 0;

        const template = document.createElement('template');
        template.innerHTML = `
            <div class="akd-aw-form">
                ${note(`Entries must be eligible in the ${e.award_year} edition, be the right type for this category, match its filter, and not already be on its shortlist.`)}
                <div class="akd-aw-search">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <input type="search" class="akd-admin-field__input" data-pick-search placeholder="Search eligible entries"
                        aria-label="Search eligible entries" maxlength="100" autocomplete="off">
                </div>
                <ul class="akd-aw-picklist" data-pick-list role="list"></ul>
                <p class="akd-admin-field__hint" data-pick-status role="status" aria-live="polite"></p>
                <div class="akd-aw-more" data-pick-more hidden>
                    <button type="button" class="akd-admin-btn" data-pick-more-btn>Show more</button>
                </div>
            </div>`;

        const root = template.content.firstElementChild;
        const list = root.querySelector('[data-pick-list]');
        const status = root.querySelector('[data-pick-status]');
        const more = root.querySelector('[data-pick-more]');
        const search = root.querySelector('[data-pick-search]');

        const info = document.createElement('span');
        info.className = 'akd-aw-pickinfo';
        info.setAttribute('aria-live', 'polite');

        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'akd-admin-btn';
        cancelBtn.textContent = 'Cancel';
        cancelBtn.addEventListener('click', () => modal.close());

        const addBtn = document.createElement('button');
        addBtn.type = 'button';
        addBtn.className = 'akd-admin-btn akd-admin-btn--primary';
        addBtn.textContent = 'Add selected';

        const footer = document.createDocumentFragment();
        footer.append(info, cancelBtn, addBtn);

        function updateFooter() {
            const count = local.selected.size;
            const over = count > remaining;
            info.textContent = over
                ? `${count} selected, but only ${remaining} more can be added`
                : `${count} selected · ${remaining} more can be added`;
            info.classList.toggle('is-over', over);
            addBtn.disabled = count === 0 || over || local.adding;
        }

        function renderItems() {
            list.replaceChildren(...local.items.map((item) => {
                const li = document.createElement('li');
                li.className = 'akd-aw-pick';
                li.dataset.entry = String(item.id);
                li.innerHTML = `
                    <label class="akd-aw-check">
                        <input type="checkbox" data-pick ${local.selected.has(item.id) ? 'checked' : ''} aria-label="Select ${esc(item.title)}">
                        <span class="akd-aw-check__box" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
                    </label>
                    <span class="akd-aw-cand__thumb">${thumb(item)}</span>
                    <div class="akd-aw-cand__main">
                        <span class="akd-aw-cand__title">${esc(item.title)}</span>
                        <p class="akd-aw-cand__sub">${esc(describe(item))}</p>
                        <p class="akd-admin-field__error" data-pick-error aria-live="polite"></p>
                    </div>
                    ${item.eligibility?.is_new ? '<span class="akd-aw-badge akd-aw-badge--done">New</span>' : ''}`;
                return li;
            }));

            more.hidden = !local.hasMore;
            status.textContent = local.items.length
                ? `${local.total} eligible ${local.total === 1 ? 'entry' : 'entries'}`
                : (local.loading ? 'Searching...' : 'No eligible entries match.');
            updateFooter();
        }

        async function loadPicks({ append = false } = {}) {
            const token = ++local.seq;
            local.loading = true;
            status.textContent = 'Searching...';

            try {
                const params = new URLSearchParams({ offset: String(append ? local.items.length : 0), limit: String(PAGE) });
                if (local.q) params.set('q', local.q);
                const result = await api(`${API}/categories/${category.id}/picker?${params}`);
                if (token !== local.seq) return;
                if (result.success === false) throw new Error(result.message || 'Request failed');

                const incoming = result.items || [];

                if (append) {
                    const known = new Set(local.items.map((item) => item.id));
                    local.items = local.items.concat(incoming.filter((item) => !known.has(item.id)));
                } else {
                    local.items = incoming;
                }

                local.total = result.total ?? local.items.length;
                local.hasMore = Boolean(result.has_more);
            } catch (err) {
                if (token !== local.seq) return;
                local.items = [];
                local.hasMore = false;
                status.textContent = "Couldn't load the entries.";
            } finally {
                if (token === local.seq) {
                    local.loading = false;
                    if (local.items.length || !status.textContent.startsWith("Couldn't")) renderItems();
                }
            }
        }

        search.addEventListener('input', () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => {
                local.q = search.value.replace(/\s+/g, ' ').trim();
                loadPicks();
            }, SEARCH_DELAY);
        });

        list.addEventListener('change', (event) => {
            const box = event.target.closest('[data-pick]');
            if (!box) return;
            const id = Number(box.closest('[data-entry]').dataset.entry);
            box.checked ? local.selected.add(id) : local.selected.delete(id);
            updateFooter();
        });

        root.querySelector('[data-pick-more-btn]').addEventListener('click', () => loadPicks({ append: true }));

        addBtn.addEventListener('click', async () => {
            if (local.adding || !local.selected.size) return;
            local.adding = true;
            state.busy = true;
            cancelBtn.disabled = true;
            list.querySelectorAll('[data-pick-error]').forEach((el) => { el.textContent = ''; });
            setLoading(addBtn, 'Adding...');

            try {
                const result = await api(`${API}/categories/${category.id}/shortlist`, {
                    method: 'POST', body: { entry_ids: Array.from(local.selected) },
                });

                if (result.success === false) {
                    let shown = false;

                    Object.entries(result.errors || {}).forEach(([key, message]) => {
                        const slot = list.querySelector(`[data-entry="${key}"] [data-pick-error]`);

                        if (slot) {
                            slot.textContent = message;
                            shown = true;
                        } else {
                            status.textContent = message;
                            shown = true;
                        }
                    });

                    if (!shown) notifyError(result.message || 'Could not add the candidates.');
                    return;
                }

                success(result.message || 'Candidates added.');
                await modal.close();
                state.busy = false;
                await load();
            } catch (err) {
                handleApiError(err, 'Could not add the candidates.');
            } finally {
                local.adding = false;
                state.busy = false;
                cancelBtn.disabled = false;
                clearLoading(addBtn);
                updateFooter();
            }
        });

        updateFooter();
        loadPicks();

        modal.open({
            title: 'Add candidates',
            subtitle: category.name,
            content: root,
            footer,
            size: 'lg',
            className: 'akd-aw-modal',
            initialFocus: search,
        });
    }

    // =========================================================================
    // Events (the panel element persists; its content is replaced)
    // =========================================================================
    panel.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-sl]');
        if (!trigger || !panel.contains(trigger)) return;

        switch (trigger.dataset.sl) {
            case 'publish': publishToggle(true, trigger); break;
            case 'unpublish': publishToggle(false, trigger); break;
            case 'start': startNominations(trigger); break;
            case 'retry': state.error = false; load(); break;
            case 'add': {
                const entry = state.data?.categories.find((item) => String(item.category.id) === trigger.dataset.category);
                if (entry) openPicker(entry);
                break;
            }
            case 'remove':
                removeCandidate(Number(trigger.dataset.category), Number(trigger.dataset.entryId), trigger);
                break;
            default: break;
        }
    });

    // <details> toggles don't bubble, so listen in the capture phase to remember which are open.
    panel.addEventListener('toggle', (event) => {
        const details = event.target.closest?.('[data-cat]');
        if (!details) return;
        const id = Number(details.dataset.cat);
        details.open ? state.open.add(id) : state.open.delete(id);
    }, true);

    return { render, show };
}