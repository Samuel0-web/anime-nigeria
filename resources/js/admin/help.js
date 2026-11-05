// resources/js/admin/help.js
// Help Centre admin: Articles and Categories tabs, database search/filter/pagination, bulk delete,
// category create/edit/reorder/show-hide. The article editor lives in help-editor.js.
// Toasts never include user text; names and titles only go through textContent (confirm dialog) or escapeHtml.

import { api, handleApiError } from '../modules/api';
import { success, error as notifyError } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useModal } from '../modules/modal';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { initSelect } from '../modules/select-menu';
import {
    collapseSpaces, escapeHtml, setFieldError, clearFieldError, hasFieldError, focusFirstError,
} from './form-utils';
import { openHelpEditor } from './help-editor';

const API = '/admin/api/help';
const TABS = ['articles', 'categories'];
const HASHES = { articles: '', categories: '#categories' };
const NAME_PATTERN = /^[\p{L}\p{N}][\p{L}\p{N} &'\u2019().,\/-]*$/u;
const SEARCH_DEBOUNCE_MS = 300;
const dateFormatter = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' });
const plural = (count, one, many) => `${count} ${count === 1 ? one : many}`;

function formatDate(iso) {
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? '' : dateFormatter.format(d);
}

export function initAdminHelp() {
    const root = document.getElementById('akdHelp');
    const dataEl = document.getElementById('akdHelpData');
    if (!root || !dataEl) return;

    const boot = JSON.parse(dataEl.textContent || '{}');
    const modal = useModal();
    const confirmDialog = useConfirmDialog();

    const state = {
        tab: 'articles',
        busy: false,
        counts: boot.articles?.counts || { draft: 0, published: 0 },
        articles: {
            items: boot.articles?.items || [], has_more: Boolean(boot.articles?.has_more), page: 1,
            loading: false, error: Boolean(boot.loadError), seq: 0, loaded: true,
            filters: { status: '', category: '', q: '' },
        },
        categories: { items: boot.categories || [], loading: false, error: Boolean(boot.loadError), seq: 0, loaded: true },
        selected: { articles: new Set(), categories: new Set() },
        last: { articles: null, categories: null },
    };

    // ------------------------------------------------------------------ elements
    const tabButtons = Array.from(root.querySelectorAll('[data-hc-tab]'));
    const panels = {};

    TABS.forEach((kind) => {
        const panel = root.querySelector(`[data-hc-panel="${kind}"]`);
        if (!panel) return;

        panels[kind] = {
            panel,
            summary: panel.querySelector('[data-summary]'),
            head: panel.querySelector('[data-list-head]'),
            selectAll: panel.querySelector('[data-select-all]'),
            list: panel.querySelector('[data-list]'),
            skeleton: panel.querySelector('[data-skeleton]'),
            empty: panel.querySelector('[data-empty]'),
            error: panel.querySelector('[data-error]'),
            more: panel.querySelector('[data-more]'),
            search: panel.querySelector('[data-search]'),
            searchClear: panel.querySelector('[data-search-clear]'),
        };
    });

    // The fixed bulk bars live outside #akdHelp, like the Blog page.
    const bars = {};
    document.querySelectorAll('[data-bulkbar]').forEach((bar) => { bars[bar.dataset.bulkbar] = bar; });

    function syncBulkbars() {
        let any = false;

        Object.entries(bars).forEach(([kind, bar]) => {
            const count = state.selected[kind].size;
            const visible = state.tab === kind && count > 0;
            bar.classList.toggle('is-visible', visible);
            bar.querySelector('[data-bulk-count]').textContent = `${count} selected`;
            if (visible) any = true;
        });

        root.classList.toggle('has-selection', any);
    }

    // ------------------------------------------------------------------ row templates
    const checkboxHtml = (label, checked) => `
        <label class="akd-ann-check">
            <input type="checkbox" data-select-row ${checked ? 'checked' : ''} aria-label="${escapeHtml(label)}">
            <span class="akd-ann-check__box" aria-hidden="true">
                <i class="fa-solid fa-check"></i><i class="fa-solid fa-minus"></i>
            </span>
        </label>`;

    const iconButton = (action, icon, label, extraClass = '', disabled = false) => `
        <button type="button" class="akd-ann-iconbtn${extraClass}" data-action="${action}"
            aria-label="${escapeHtml(label)}" title="${escapeHtml(label)}"${disabled ? ' disabled' : ''}>
            <i class="${icon}" aria-hidden="true"></i>
        </button>`;

    function articleRow(item) {
        const selected = state.selected.articles.has(item.id);
        const published = item.status === 'published';
        const iso = published ? item.published_at : item.updated_at;

        return `
            <li class="akd-bl-row${selected ? ' is-selected' : ''}" data-id="${item.id}">
                ${checkboxHtml(`Select ${item.title}`, selected)}
                <div class="akd-bl-row__main">
                    <span class="akd-bl-mark" aria-hidden="true"><i class="fa-regular fa-file-lines"></i></span>
                    <div class="akd-bl-row__text">
                        <div class="akd-bl-row__titleline">
                            <button type="button" class="akd-bl-row__title" data-action="edit">${escapeHtml(item.title)}</button>
                        </div>
                        <p class="akd-bl-row__sub akd-bl-mono">${escapeHtml(item.slug)}</p>
                    </div>
                </div>
                <div class="akd-bl-row__meta">
                    <div class="akd-bl-cell"><span class="akd-bl-status akd-bl-status--${published ? 'published' : 'draft'}">${published ? 'Published' : 'Draft'}</span></div>
                    <div class="akd-bl-cell akd-bl-cell--date">
                        <time datetime="${escapeHtml(iso || '')}">${escapeHtml(formatDate(iso))}</time>
                        <span class="akd-bl-cell__label">${published ? 'Published' : 'Last edited'}</span>
                    </div>
                    <div class="akd-bl-cell">${escapeHtml(item.category || '')}</div>
                </div>
                <div class="akd-bl-row__actions">
                    ${iconButton('edit', 'fa-solid fa-pen', `Edit ${item.title}`)}
                    ${iconButton('delete', 'fa-regular fa-trash-can', `Delete ${item.title}`, ' akd-ann-iconbtn--danger')}
                </div>
            </li>`;
    }

    function categoryRow(item, index, total) {
        const selected = state.selected.categories.has(item.id);
        const visible = item.is_published;

        return `
            <li class="akd-bl-row${selected ? ' is-selected' : ''}" data-id="${item.id}">
                ${checkboxHtml(`Select ${item.name}`, selected)}
                <div class="akd-bl-row__main">
                    <span class="akd-bl-mark" aria-hidden="true"><i class="fa-solid ${escapeHtml(item.icon)}"></i></span>
                    <div class="akd-bl-row__text">
                        <div class="akd-bl-row__titleline">
                            <button type="button" class="akd-bl-row__title" data-action="edit">${escapeHtml(item.name)}</button>
                            <span class="akd-bl-status akd-bl-status--${visible ? 'published' : 'draft'}">${visible ? 'Visible' : 'Hidden'}</span>
                        </div>
                        <p class="akd-bl-row__sub akd-bl-mono">${escapeHtml(item.slug)}</p>
                    </div>
                </div>
                <div class="akd-bl-row__meta">
                    <div class="akd-bl-cell akd-bl-cell--desc">${item.description
                        ? escapeHtml(item.description) : '<span class="akd-bl-muted">No description</span>'}</div>
                    <div class="akd-bl-cell">${Number(item.published_count)} published
                        <span class="akd-bl-cell__label">${Number(item.total_count)} in total</span></div>
                </div>
                <div class="akd-bl-row__actions">
                    ${iconButton('move-up', 'fa-solid fa-arrow-up', `Move ${item.name} up`, '', index === 0)}
                    ${iconButton('move-down', 'fa-solid fa-arrow-down', `Move ${item.name} down`, '', index === total - 1)}
                    ${iconButton('toggle', visible ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye',
                        visible ? `Hide ${item.name} from members` : `Show ${item.name} to members`)}
                    ${iconButton('edit', 'fa-solid fa-pen', `Edit ${item.name}`)}
                    ${iconButton('delete', 'fa-regular fa-trash-can', `Delete ${item.name}`, ' akd-ann-iconbtn--danger')}
                </div>
            </li>`;
    }

    // ------------------------------------------------------------------ rendering
    const isFiltered = () => Boolean(state.articles.filters.status || state.articles.filters.category || state.articles.filters.q);
    const articleTotal = () => (state.counts.draft || 0) + (state.counts.published || 0);

    function summaryFor(kind) {
        if (kind === 'articles') {
            if (!isFiltered()) return plural(articleTotal(), 'article', 'articles');
            const n = state.articles.items.length;
            return `${n}${state.articles.has_more ? '+' : ''} ${n === 1 ? 'result' : 'results'}`;
        }

        return plural(state.categories.items.length, 'category', 'categories');
    }

    function emptyFor(kind) {
        if (kind === 'categories') {
            return { icon: 'fa-tags', title: 'No categories yet',
                text: 'Categories group Help articles. New categories start hidden until you show them.',
                label: 'New category', action: 'create' };
        }

        const { status, category, q } = state.articles.filters;

        if (q || category) {
            return { icon: 'fa-magnifying-glass', title: 'No matching articles',
                text: 'Try a different search, or clear the filters.', label: 'Clear filters', action: 'clear-filters' };
        }

        if (status === 'draft') {
            return { icon: 'fa-file-lines', title: 'No drafts', text: 'Drafts are never visible to members.',
                label: 'New article', action: 'create' };
        }

        if (status === 'published') {
            return { icon: 'fa-file-lines', title: 'Nothing published yet',
                text: 'A published article is visible once its category is visible too.',
                label: 'New article', action: 'create' };
        }

        return { icon: 'fa-circle-question', title: 'No articles yet',
            text: 'Write your first Help article. It stays a draft until you publish it.',
            label: 'New article', action: 'create' };
    }

    function fillEmpty(kind) {
        const spec = emptyFor(kind);
        const empty = panels[kind].empty;
        empty.querySelector('[data-empty-icon]').className = `fa-solid ${spec.icon}`;
        empty.querySelector('[data-empty-title]').textContent = spec.title;
        empty.querySelector('[data-empty-text]').textContent = spec.text;
        const button = empty.querySelector('[data-empty-action]');
        button.hidden = !spec.label;
        button.textContent = spec.label;
        button.dataset.action = spec.action;
    }

    function renderCounts() {
        const setTabCount = (kind, value) => {
            const el = root.querySelector(`[data-tab-count="${kind}"]`);
            if (el) el.textContent = String(value);
        };

        setTabCount('articles', articleTotal());
        setTabCount('categories', state.categories.items.length);

        root.querySelectorAll('[data-status-count]').forEach((el) => {
            const key = el.dataset.statusCount;
            el.textContent = String(key === 'all' ? articleTotal() : (state.counts[key] || 0));
        });

        root.querySelectorAll('[data-status-filter]').forEach((chip) => {
            const key = chip.dataset.statusFilter === 'all' ? '' : chip.dataset.statusFilter;
            chip.setAttribute('aria-pressed', String(key === state.articles.filters.status));
        });
    }

    const categorySelect = initSelect(root.querySelector('[data-filter-category]'), {
        options: [{ value: '', label: 'All categories' }],
        value: '',
        title: 'Category',
        onChange: (value) => {
            state.articles.filters.category = value;
            fetchArticles();
        },
    });

    function renderCategorySelect() {
        if (state.articles.filters.category
            && !state.categories.items.some((c) => String(c.id) === state.articles.filters.category)) {
            state.articles.filters.category = '';
        }

        categorySelect.setOptions([{ value: '', label: 'All categories' }]
            .concat(state.categories.items.map((c) => ({ value: String(c.id), label: c.name }))));
        categorySelect.setValue(state.articles.filters.category);
    }

    function render(kind) {
        const els = panels[kind];
        if (!els) return;

        const data = state[kind];
        const hasItems = data.items.length > 0;

        els.list.innerHTML = kind === 'articles'
            ? data.items.map(articleRow).join('')
            : data.items.map((item, i) => categoryRow(item, i, data.items.length)).join('');
        els.list.classList.toggle('is-loading', data.loading && hasItems);
        els.skeleton.hidden = !(data.loading && !hasItems);
        els.head.hidden = !hasItems;
        els.error.hidden = !(data.error && !hasItems && !data.loading);

        const showEmpty = !hasItems && !data.error && !data.loading && data.loaded;
        els.empty.hidden = !showEmpty;
        if (showEmpty) fillEmpty(kind);

        if (els.more) els.more.hidden = !data.has_more;
        if (els.summary) els.summary.textContent = summaryFor(kind);

        renderCounts();
        updateSelection(kind);
    }

    function updateSelection(kind) {
        const els = panels[kind];
        if (!els) return;

        const set = state.selected[kind];
        syncBulkbars();

        els.list.querySelectorAll('[data-id]').forEach((row) => {
            const on = set.has(Number(row.dataset.id));
            row.classList.toggle('is-selected', on);
            const box = row.querySelector('[data-select-row]');
            if (box) box.checked = on;
        });

        const items = state[kind].items;
        const chosen = items.filter((item) => set.has(item.id)).length;
        els.selectAll.checked = items.length > 0 && chosen === items.length;
        els.selectAll.indeterminate = chosen > 0 && chosen < items.length;
    }

    function pruneSelection(kind) {
        const ids = new Set(state[kind].items.map((item) => item.id));
        state.selected[kind].forEach((id) => { if (!ids.has(id)) state.selected[kind].delete(id); });
    }

    // ------------------------------------------------------------------ tabs
    function tabFromHash() {
        const found = Object.entries(HASHES).find(([, hash]) => hash && hash === location.hash)?.[0];
        return found && panels[found] ? found : 'articles';
    }

    function setTab(tab, { focus = false } = {}) {
        if (!panels[tab]) return;
        state.tab = tab;

        tabButtons.forEach((button) => {
            const active = button.dataset.hcTab === tab;
            button.setAttribute('aria-selected', String(active));
            button.tabIndex = active ? 0 : -1;

            if (active) {
                if (focus) button.focus();
                button.scrollIntoView({ inline: 'nearest', block: 'nearest' });
            }
        });

        Object.entries(panels).forEach(([kind, els]) => { els.panel.hidden = kind !== tab; });
        history.replaceState(null, '', HASHES[tab] || location.pathname + location.search);
        syncBulkbars();
    }

    tabButtons.forEach((button) => {
        button.addEventListener('click', () => setTab(button.dataset.hcTab));

        button.addEventListener('keydown', (event) => {
            const order = tabButtons.map((b) => b.dataset.hcTab);
            const index = order.indexOf(state.tab);
            let next = null;

            if (event.key === 'ArrowRight') next = order[(index + 1) % order.length];
            else if (event.key === 'ArrowLeft') next = order[(index - 1 + order.length) % order.length];
            else if (event.key === 'Home') next = order[0];
            else if (event.key === 'End') next = order[order.length - 1];

            if (next) {
                event.preventDefault();
                setTab(next, { focus: true });
            }
        });
    });

    // ------------------------------------------------------------------ data loading
    function articleUrl(page) {
        const { status, category, q } = state.articles.filters;
        const params = new URLSearchParams();
        if (status) params.set('status', status);
        if (category) params.set('category', category);
        if (q) params.set('q', q);
        params.set('page', String(page));

        return `${API}/articles?${params}`;
    }

    async function fetchArticles({ append = false } = {}) {
        const data = state.articles;
        const token = ++data.seq;
        const page = append ? data.page + 1 : 1;
        data.loading = true;
        data.error = false;
        render('articles');

        try {
            const result = await api(articleUrl(page));
            if (token !== data.seq) return;
            if (result.success === false) throw new Error('Request failed');

            const incoming = result.items || [];

            if (append) {
                const known = new Set(data.items.map((item) => item.id));
                data.items = data.items.concat(incoming.filter((item) => !known.has(item.id)));
            } else {
                data.items = incoming;
            }

            data.page = result.page ?? page;
            data.has_more = Boolean(result.has_more);
            data.loaded = true;
            if (result.counts) state.counts = result.counts;
            pruneSelection('articles');
        } catch (err) {
            if (token !== data.seq) return;
            data.error = true;
            if (data.items.length) handleApiError(err, 'Could not refresh the list.');
        } finally {
            if (token === data.seq) {
                data.loading = false;
                render('articles');
            }
        }
    }

    async function fetchCategories() {
        const data = state.categories;
        const token = ++data.seq;
        data.loading = true;
        data.error = false;
        render('categories');

        try {
            const result = await api(`${API}/categories`);
            if (token !== data.seq) return;
            if (result.success === false) throw new Error('Request failed');
            data.items = result.items || [];
            data.loaded = true;
            pruneSelection('categories');
        } catch (err) {
            if (token !== data.seq) return;
            data.error = true;
            if (data.items.length) handleApiError(err, 'Could not refresh the list.');
        } finally {
            if (token === data.seq) {
                data.loading = false;
                renderCategorySelect();
                render('categories');
            }
        }
    }

    async function runExclusive(task) {
        if (state.busy) return;
        state.busy = true;
        root.classList.add('is-busy');
        root.setAttribute('aria-busy', 'true');
        Object.values(bars).forEach((bar) => bar.classList.add('is-busy'));

        try {
            await task();
        } finally {
            state.busy = false;
            root.classList.remove('is-busy');
            root.setAttribute('aria-busy', 'false');
            Object.values(bars).forEach((bar) => bar.classList.remove('is-busy'));
        }
    }

    // ------------------------------------------------------------------ articles
    function openEditor(id) {
        if (!state.categories.items.length) {
            notifyError('Create a category first. Every article needs one.');
            setTab('categories');
            return;
        }

        openHelpEditor({
            id,
            categories: state.categories.items,
            onChange: () => { fetchArticles(); fetchCategories(); },
        });
    }

    async function deleteArticles(ids) {
        if (!ids.length || state.busy) return;

        const items = ids.map((id) => state.articles.items.find((a) => a.id === id)).filter(Boolean);
        const live = items.filter((a) => a.status === 'published').length;
        const single = ids.length === 1;

        const confirmed = await confirmDialog.ask({
            title: single ? 'Delete this article permanently?' : `Delete ${ids.length} articles permanently?`,
            message: `${single ? `"${items[0]?.title ?? 'This article'}" will be erased` : `These ${ids.length} articles will be erased`}`
                + ` with ${single ? 'its' : 'their'} member feedback and reading data. This can't be undone.`
                + (live ? ` ${live === 1 ? 'One is' : `${live} are`} live to members right now.` : '')
                + ' To hide an article without losing it, unpublish it instead.',
            confirmLabel: single ? 'Delete forever' : `Delete ${ids.length} forever`,
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed) return;

        await runExclusive(async () => {
            try {
                const result = await api(`${API}/articles`, { method: 'DELETE', body: { ids } });

                if (result.success === false) {
                    notifyError(result.message || 'Could not delete the articles.');
                    return;
                }

                ids.forEach((id) => state.selected.articles.delete(id));
                success(`${plural(Number(result.deleted) || ids.length, 'article', 'articles')} deleted.`);
                await Promise.all([fetchArticles(), fetchCategories()]);
            } catch (err) {
                handleApiError(err, 'Could not delete the articles.');
            }
        });
    }

    // ------------------------------------------------------------------ shared form modal
    function formModal({ title, subtitle, form, fields, submitLabel, initialFocus, read, validate, send, doneMessage, onDone }) {
        const initial = JSON.stringify(read());
        let saving = false;
        let committed = false;

        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'akd-admin-btn';
        cancelBtn.textContent = 'Cancel';
        cancelBtn.addEventListener('click', () => modal.close());

        const saveBtn = document.createElement('button');
        saveBtn.type = 'submit';
        saveBtn.setAttribute('form', form.id);
        saveBtn.className = 'akd-admin-btn akd-admin-btn--primary';
        saveBtn.textContent = submitLabel;

        const footer = document.createDocumentFragment();
        footer.append(cancelBtn, saveBtn);

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (saving) return;

            if (!validate()) {
                focusFirstError(form);
                return;
            }

            saving = true;
            cancelBtn.disabled = true;
            setLoading(saveBtn, 'Saving...');

            try {
                const result = await send(read());

                if (result.success === false) {
                    const unmatched = [];

                    Object.entries(result.errors || {}).forEach(([key, message]) => {
                        if (fields[key]) setFieldError(fields[key], message);
                        else unmatched.push(message);
                    });

                    if (!result.errors) unmatched.push(result.message || 'Could not save your changes.');
                    if (unmatched.length) notifyError(unmatched[0]);
                    focusFirstError(form);
                    return;
                }

                committed = true;
                success(doneMessage);
                await modal.close();
                await onDone(result);
            } catch (err) {
                handleApiError(err, 'Could not save your changes.');
            } finally {
                saving = false;
                cancelBtn.disabled = false;
                clearLoading(saveBtn);
            }
        });

        modal.open({
            title, subtitle, content: form, footer, size: 'default', className: 'akd-bl-modal', initialFocus,
            beforeClose: async () => {
                if (committed) return true;
                if (saving) return false;
                if (JSON.stringify(read()) === initial) return true;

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

    // ------------------------------------------------------------------ categories
    function openCategoryForm(item = null) {
        if (state.busy) return;
        const isEdit = item !== null;
        const icons = boot.icons || [];
        const currentIcon = item?.icon ?? 'fa-circle-question';

        const iconChoices = icons.map((icon) => `
            <label class="akd-hc-icon" title="${escapeHtml(icon.replace('fa-', '').replace(/-/g, ' '))}">
                <input type="radio" name="icon" value="${escapeHtml(icon)}" ${icon === currentIcon ? 'checked' : ''}>
                <span><i class="fa-solid ${escapeHtml(icon)}" aria-hidden="true"></i></span>
                <span class="visually-hidden">${escapeHtml(icon.replace('fa-', '').replace(/-/g, ' '))}</span>
            </label>`).join('');

        const template = document.createElement('template');
        template.innerHTML = `
            <form class="akd-ann-form" id="hcCategoryForm" novalidate>
                <div class="akd-admin-field" data-field="name">
                    <label class="akd-admin-field__label" for="hcCatName">Name</label>
                    <div class="akd-admin-field__control">
                        <input type="text" id="hcCatName" class="akd-admin-field__input" maxlength="40" autocomplete="off"
                            value="${escapeHtml(item?.name ?? '')}" placeholder="Getting started" aria-describedby="hcCatName-error">
                    </div>
                    <p class="akd-admin-field__error" id="hcCatName-error" data-field-error aria-live="polite"></p>
                </div>
                <div class="akd-admin-field" data-field="description">
                    <div class="akd-ann-labelrow">
                        <label class="akd-admin-field__label" for="hcCatDesc">Description <span class="akd-bl-optional">Optional</span></label>
                        <span class="akd-ann-counter" data-counter aria-hidden="true"></span>
                    </div>
                    <textarea id="hcCatDesc" class="akd-admin-field__input akd-bl-textarea" maxlength="240" rows="3"
                        aria-describedby="hcCatDesc-error">${escapeHtml(item?.description ?? '')}</textarea>
                    <p class="akd-admin-field__error" id="hcCatDesc-error" data-field-error aria-live="polite"></p>
                </div>
                <fieldset class="akd-admin-field akd-ann-fieldset" data-field="icon">
                    <legend class="akd-admin-field__label">Icon</legend>
                    <div class="akd-hc-icons">${iconChoices}</div>
                    <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
                </fieldset>
                <div class="akd-admin-field" data-field="is_published">
                    <label class="akd-ann-switch">
                        <input type="checkbox" role="switch" data-published ${item?.is_published ? 'checked' : ''}>
                        <span class="akd-ann-switch__track" aria-hidden="true"></span>
                        <span class="akd-ann-switch__text">Visible to members</span>
                    </label>
                    <p class="akd-admin-field__hint">A visible category only appears once it has a published article. New categories start hidden.</p>
                </div>
            </form>`;

        const form = template.content.firstElementChild;
        const fields = {};
        form.querySelectorAll('[data-field]').forEach((f) => { fields[f.dataset.field] = f; });

        const nameInput = fields.name.querySelector('input');
        const descInput = fields.description.querySelector('textarea');
        const counter = form.querySelector('[data-counter]');
        const publishedInput = form.querySelector('[data-published]');
        const chosenIcon = () => form.querySelector('input[name="icon"]:checked')?.value ?? '';

        const updateCounter = () => {
            const length = Array.from(descInput.value).length;
            counter.textContent = `${length} / 240`;
            counter.classList.toggle('is-over', length > 240);
        };

        descInput.addEventListener('input', updateCounter);
        nameInput.addEventListener('input', () => hasFieldError(fields.name) && clearFieldError(fields.name));
        descInput.addEventListener('input', () => hasFieldError(fields.description) && clearFieldError(fields.description));
        updateCounter();

        formModal({
            title: isEdit ? 'Edit category' : 'New category',
            subtitle: 'Categories group articles in the Help Centre.',
            form, fields, initialFocus: nameInput,
            submitLabel: isEdit ? 'Save changes' : 'Create category',
            read: () => ({
                name: collapseSpaces(nameInput.value), description: collapseSpaces(descInput.value),
                icon: chosenIcon(), is_published: publishedInput.checked,
            }),
            validate: () => {
                let valid = true;
                clearFieldError(fields.name);
                clearFieldError(fields.description);
                clearFieldError(fields.icon);
                const name = collapseSpaces(nameInput.value);

                if (name.length < 2 || name.length > 40) {
                    setFieldError(fields.name, 'Name must be between 2 and 40 characters.');
                    valid = false;
                } else if (!NAME_PATTERN.test(name)) {
                    setFieldError(fields.name, 'Use letters, numbers, spaces and basic punctuation only.');
                    valid = false;
                }

                if (Array.from(descInput.value).length > 240) {
                    setFieldError(fields.description, 'Description must not exceed 240 characters.');
                    valid = false;
                }

                if (!chosenIcon()) {
                    setFieldError(fields.icon, 'Choose an icon.');
                    valid = false;
                }

                return valid;
            },
            send: (body) => api(isEdit ? `${API}/categories/${item.id}` : `${API}/categories`,
                { method: isEdit ? 'PUT' : 'POST', body }),
            doneMessage: isEdit ? 'Category updated.' : 'Category created.',
            onDone: () => Promise.all([fetchCategories(), fetchArticles()]),
        });
    }

    async function toggleCategory(item) {
        await runExclusive(async () => {
            try {
                const result = await api(`${API}/categories/${item.id}`,
                    { method: 'PUT', body: { is_published: !item.is_published } });

                if (result.success === false) {
                    notifyError(result.message || 'Could not change the category.');
                    return;
                }

                success(item.is_published ? 'Category hidden from members.' : 'Category is now visible to members.');
                await fetchCategories();
            } catch (err) {
                handleApiError(err, 'Could not change the category.');
            }
        });
    }

    async function moveCategory(id, delta) {
        const items = state.categories.items;
        const from = items.findIndex((c) => c.id === id);
        const to = from + delta;
        if (from < 0 || to < 0 || to >= items.length || state.busy) return;

        const next = items.slice();
        [next[from], next[to]] = [next[to], next[from]];
        state.categories.items = next; // shown straight away; the server's list replaces it below
        render('categories');

        await runExclusive(async () => {
            try {
                const result = await api(`${API}/categories/reorder`,
                    { method: 'POST', body: { ids: next.map((c) => c.id) } });

                if (result.success === false) {
                    notifyError(result.message || 'Could not reorder the categories.');
                    await fetchCategories();
                    return;
                }

                state.categories.items = result.items || next;
                renderCategorySelect();
                render('categories');
            } catch (err) {
                handleApiError(err, 'Could not reorder the categories.');
                await fetchCategories();
            }
        });
    }

    async function deleteCategories(ids) {
        if (!ids.length || state.busy) return;

        const items = ids.map((id) => state.categories.items.find((c) => c.id === id)).filter(Boolean);

        // The API refuses non-empty categories; say why before asking.
        if (items.some((c) => c.total_count > 0)) {
            notifyError('A category that still has articles cannot be deleted. Move or delete its articles first.');
            return;
        }

        const single = ids.length === 1;
        const confirmed = await confirmDialog.ask({
            title: single ? 'Delete this category?' : `Delete ${ids.length} categories?`,
            message: single
                ? `"${items[0]?.name ?? 'This category'}" has no articles and will be removed. This can't be undone.`
                : `These ${ids.length} categories have no articles and will be removed. This can't be undone.`,
            confirmLabel: single ? 'Delete' : `Delete ${ids.length}`,
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed) return;

        await runExclusive(async () => {
            try {
                const result = await api(`${API}/categories`, { method: 'DELETE', body: { ids } });

                if (result.success === false) {
                    notifyError(result.message || 'Could not delete the categories.');
                    return;
                }

                ids.forEach((id) => state.selected.categories.delete(id));
                success(`${plural(Number(result.deleted) || ids.length, 'category', 'categories')} deleted.`);
                await fetchCategories();
            } catch (err) {
                handleApiError(err, 'Could not delete the categories.');
            }
        });
    }

    // ------------------------------------------------------------------ search and filters
    let searchTimer = 0;
    const searchInput = panels.articles.search;

    searchInput.addEventListener('input', () => {
        const value = collapseSpaces(searchInput.value);
        panels.articles.searchClear.hidden = value === '';
        clearTimeout(searchTimer);

        searchTimer = setTimeout(() => {
            if (state.articles.filters.q === value) return;
            state.articles.filters.q = value;
            fetchArticles();
        }, SEARCH_DEBOUNCE_MS);
    });

    searchInput.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        clearTimeout(searchTimer);
        state.articles.filters.q = collapseSpaces(searchInput.value);
        fetchArticles();
    });

    function clearFilters() {
        state.articles.filters = { status: '', category: '', q: '' };
        searchInput.value = '';
        panels.articles.searchClear.hidden = true;
        renderCategorySelect();
        fetchArticles();
    }

    root.addEventListener('change', (event) => {
        const target = event.target;

        if (target instanceof HTMLInputElement && target.hasAttribute('data-select-all')) {
            const kind = target.closest('[data-hc-panel]')?.dataset.hcPanel;
            if (!kind) return;
            const set = state.selected[kind];
            state[kind].items.forEach((item) => (target.checked ? set.add(item.id) : set.delete(item.id)));
            state.last[kind] = null;
            updateSelection(kind);
        }
    });

    // ------------------------------------------------------------------ clicks
    root.addEventListener('click', (event) => {
        const checkbox = event.target.closest('input[data-select-row]');

        if (checkbox) {
            const kind = checkbox.closest('[data-hc-panel]')?.dataset.hcPanel;
            if (!kind) return;

            const set = state.selected[kind];
            const id = Number(checkbox.closest('[data-id]')?.dataset.id);

            if (event.shiftKey && state.last[kind] !== null && state.last[kind] !== id) {
                const items = state[kind].items;
                const a = items.findIndex((item) => item.id === id);
                const b = items.findIndex((item) => item.id === state.last[kind]);

                if (a !== -1 && b !== -1) {
                    const [start, end] = [a, b].sort((x, y) => x - y);
                    items.slice(start, end + 1).forEach((item) => set.add(item.id));
                }
            } else if (checkbox.checked) {
                set.add(id);
            } else {
                set.delete(id);
            }

            state.last[kind] = id;
            updateSelection(kind);
            return;
        }

        const chip = event.target.closest('[data-status-filter]');

        if (chip) {
            const next = chip.dataset.statusFilter === 'all' ? '' : chip.dataset.statusFilter;
            if (state.articles.filters.status === next) return;
            state.articles.filters.status = next;
            fetchArticles();
            return;
        }

        if (event.target.closest('[data-search-clear]')) {
            searchInput.value = '';
            panels.articles.searchClear.hidden = true;
            state.articles.filters.q = '';
            searchInput.focus();
            fetchArticles();
            return;
        }

        const trigger = event.target.closest('[data-action], [data-empty-action]');
        if (!trigger || !root.contains(trigger)) return;

        const action = trigger.dataset.action;
        const kind = trigger.closest('[data-hc-panel]')?.dataset.hcPanel ?? state.tab;
        const rowId = Number(trigger.closest('[data-id]')?.dataset.id) || null;
        const item = rowId === null ? null : state[kind]?.items.find((entry) => entry.id === rowId);

        switch (action) {
            case 'create':
                if (kind === 'articles') openEditor(null);
                else openCategoryForm();
                break;

            case 'edit':
                if (!item) break;
                if (kind === 'articles') openEditor(item.id);
                else openCategoryForm(item);
                break;

            case 'delete':
                if (!item) break;
                if (kind === 'articles') deleteArticles([item.id]);
                else deleteCategories([item.id]);
                break;

            case 'toggle':
                if (item) toggleCategory(item);
                break;

            case 'move-up':
                if (item) moveCategory(item.id, -1);
                break;

            case 'move-down':
                if (item) moveCategory(item.id, 1);
                break;

            case 'load-more':
                setLoading(trigger, 'Loading...');
                fetchArticles({ append: true }).finally(() => clearLoading(trigger));
                break;

            case 'retry':
                if (kind === 'articles') fetchArticles();
                else fetchCategories();
                break;

            case 'clear-filters':
                clearFilters();
                break;

            default:
                break;
        }
    });

    Object.entries(bars).forEach(([kind, bar]) => {
        bar.addEventListener('click', (event) => {
            const button = event.target.closest('[data-bulk-action]');
            if (!button) return;

            const ids = Array.from(state.selected[kind]);

            if (button.dataset.bulkAction === 'clear') {
                state.selected[kind].clear();
                state.last[kind] = null;
                updateSelection(kind);
            } else if (kind === 'articles') {
                deleteArticles(ids);
            } else {
                deleteCategories(ids);
            }
        });
    });

    // ------------------------------------------------------------------ initial render
    renderCategorySelect();
    TABS.forEach((kind) => render(kind));
    setTab(tabFromHash());
}