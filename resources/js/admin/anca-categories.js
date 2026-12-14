// resources/js/admin/anca-categories.js
// Community Awards > Setup > Categories. Names only reach the page through esc() or the confirm dialog.
import Sortable from 'sortablejs';
import { handleApiError } from '../modules/api';
import { success, error as notifyError } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { updateCounter, watchCounters } from './char-counter';
import { clearErrors, collect, esc, field, note, radios, showErrors, switchField, textarea } from './anaa-ui';
import { call, details, emptyCard } from './anca-shared';

const FALLBACK_HEX = '#8f8f98';
const SAVE_DELAY = 300;

const slugify = (text) => text.toLowerCase().normalize('NFKD')
    .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60).replace(/-+$/, '');

export function initAncaCategories({ panel, boot, modal, confirmDialog, getEdition, canManage, onChange }) {
    const accents = boot.accents || {};
    const eligibility = Object.entries(boot.eligibility || {});
    const state = {
        items: boot.categories || [],
        loadedFor: boot.loadError ? null : boot.edition?.id ?? null,
        loading: false,
        error: false,
        busy: false,
        seq: 0,
    };
    let sortable = null;
    let saveTimer = 0;

    const hexFor = (token) => (/^#[0-9a-f]{6}$/i.test(accents[token]?.hex || '') ? accents[token].hex : FALLBACK_HEX);

    function rules(edition) {
        const editable = canManage() && !edition.read_only;
        const comingSoon = edition.phase === 'coming_soon';

        return { editable, canCreate: editable && comingSoon, locked: !comingSoon };
    }

    function row(item, r) {
        return `
            <li class="akd-aw-cat" data-id="${item.id}" data-style="--accent:${hexFor(item.accent)}">
                ${r.editable ? `
                    <button type="button" class="akd-aw-cat__handle" data-drag-handle
                        aria-label="Reorder ${esc(item.name)}. Drag, or press the up and down arrow keys.">
                        <i class="fa-solid fa-grip-vertical" aria-hidden="true"></i>
                    </button>` : ''}
                <span class="akd-aw-cat__accent" aria-hidden="true"></span>
                <div class="akd-aw-cat__main">
                    <button type="button" class="akd-aw-cat__name" data-cat-action="open">${esc(item.name)}</button>
                    ${item.description ? `<p class="akd-aw-cat__blurb">${esc(item.description)}</p>` : ''}
                </div>
                <div class="akd-aw-cat__meta">
                    <span>${esc(item.eligibility_label)}</span>
                    ${item.is_active ? '' : '<span class="akd-aw-pill">Inactive</span>'}
                </div>
                <div class="akd-aw-cat__actions">
                    <button type="button" class="akd-aw-iconbtn" data-cat-action="open"
                        aria-label="${r.editable ? 'Edit' : 'View'} ${esc(item.name)}" title="${r.editable ? 'Edit' : 'View'}">
                        <i class="fa-solid ${r.editable ? 'fa-pen' : 'fa-eye'}" aria-hidden="true"></i>
                    </button>
                    ${r.canCreate ? `
                        <button type="button" class="akd-aw-iconbtn akd-aw-iconbtn--danger" data-cat-action="delete"
                            aria-label="Delete ${esc(item.name)}" title="Delete">
                            <i class="fa-regular fa-trash-can" aria-hidden="true"></i>
                        </button>` : ''}
                </div>
            </li>`;
    }

    function render() {
        sortable?.destroy();
        sortable = null;
        const edition = getEdition();

        if (!edition) {
            panel.innerHTML = emptyCard('fa-tags', 'No Community Awards edition', 'Categories are added once an edition exists.',
                '<button type="button" class="akd-admin-btn" data-action="goto-edition">Go to Edition</button>');
            return;
        }

        if (state.loadedFor !== edition.id && !state.loading && !state.error) {
            load(edition.id);
            return;
        }

        if (state.loading) {
            panel.innerHTML = '<section class="akd-aw-card akd-aw-empty"><p class="akd-aw-empty__text">Loading categories...</p></section>';
            return;
        }

        if (state.error) {
            panel.innerHTML = emptyCard('fa-circle-exclamation', "Couldn't load the categories", 'Check your connection and try again.',
                '<button type="button" class="akd-admin-btn" data-cat-action="retry">Try again</button>');
            return;
        }

        const r = rules(edition);
        const count = state.items.length;
        let message = '';
        if (!canManage()) message = 'You have read-only access. Only administrators can change categories.';
        else if (edition.read_only) message = 'This edition is read-only.';
        else if (r.locked) message = 'Categories can only be added or deleted before nominations open.';

        panel.innerHTML = `
            <div class="akd-aw-head">
                <div>
                    <h2 class="akd-aw-head__title">Categories</h2>
                    <p class="akd-aw-head__meta">${count} ${count === 1 ? 'category' : 'categories'}</p>
                </div>
                ${r.canCreate ? `
                    <div class="akd-aw-head__badges">
                        <button type="button" class="akd-admin-btn akd-admin-btn--primary" data-cat-action="create">
                            <i class="fa-solid fa-plus" aria-hidden="true"></i> New category
                        </button>
                    </div>` : ''}
            </div>
            ${message ? note(message) : ''}
            ${count
                ? `<ul class="akd-aw-cats" data-cat-list>${state.items.map((item) => row(item, r)).join('')}</ul>`
                : emptyCard('fa-tags', 'No categories yet', 'Categories are what members nominate and vote in.')}`;

        const list = panel.querySelector('[data-cat-list]');

        if (list && r.editable) {
            sortable = Sortable.create(list, {
                handle: '[data-drag-handle]',
                animation: 150,
                ghostClass: 'is-ghost',
                chosenClass: 'is-chosen',
                onEnd: () => queueOrderSave(list),
            });
        }
    }

    async function load(editionId) {
        const token = ++state.seq;
        state.loading = true;
        state.error = false;
        render();

        try {
            const result = await call(`/editions/${editionId}/categories`);
            if (token !== state.seq) return;
            if (result.success === false) throw new Error('Load failed');
            state.items = result.items || [];
            state.loadedFor = editionId;
        } catch {
            if (token !== state.seq) return;
            state.error = true;
        } finally {
            if (token === state.seq) {
                state.loading = false;
                render();
            }
        }
    }

    // ---- Order --------------------------------------------------------------
    function queueOrderSave(list) {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => saveOrder(list), SAVE_DELAY);
    }

    async function saveOrder(list) {
        const edition = getEdition();
        if (!edition || !list.isConnected) return;

        const ids = Array.from(list.children).map((li) => Number(li.dataset.id));
        if (ids.every((id, index) => id === state.items[index]?.id)) return;

        try {
            const result = await call(`/editions/${edition.id}/categories/order`, { method: 'PUT', body: { ids } });

            if (result.success === false) {
                notifyError(result.message || 'Could not save the order.');
                state.loadedFor = null;
                render();
                return;
            }

            const byId = new Map(state.items.map((item) => [item.id, item]));
            state.items = ids.map((id) => byId.get(id)).filter(Boolean);
            success(result.message || 'Order saved.');
        } catch (err) {
            handleApiError(err, 'Could not save the order.');
            render();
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

        if (event.key === 'ArrowUp') list.insertBefore(li, neighbour);
        else list.insertBefore(neighbour, li);
        handle.focus();
        queueOrderSave(list);
    });

    // ---- Dialogs ------------------------------------------------------------
    function dialogButton(label, className) {
        const node = document.createElement('button');
        node.type = 'button';
        node.className = className;
        node.textContent = label;
        return node;
    }

    function openView(item) {
        const template = document.createElement('template');
        template.innerHTML = `<div>${details([
            ['Name', item.name],
            ['Slug', item.slug],
            ['Who can be nominated', item.eligibility_label],
            ['Active', item.is_active ? 'Yes' : 'No'],
            ['Accent', accents[item.accent]?.label || item.accent],
            ['Description', item.description, true],
            ['Nomination prompt', item.prompt, true],
        ])}</div>`;

        const close = dialogButton('Close', 'akd-admin-btn');
        close.addEventListener('click', () => modal.close());
        const footer = document.createDocumentFragment();
        footer.append(close);

        modal.open({
            title: 'Category',
            subtitle: 'Read-only',
            content: template.content.firstElementChild,
            footer,
            size: 'lg',
            className: 'akd-aw-modal',
            initialFocus: close,
        });
    }

    function openForm(item = null) {
        const edition = getEdition();
        if (!edition || state.busy) return;

        const r = rules(edition);
        const isEdit = item !== null;
        if (!r.editable || (!isEdit && !r.canCreate)) return;

        const locked = isEdit && r.locked;
        const v = item ?? { name: '', slug: '', description: '', prompt: '', accent: 'gold', eligibility: 'all_members', is_active: true };

        const swatches = Object.entries(accents).map(([token, meta]) => `
            <label class="akd-aw-swatch" data-style="--accent:${hexFor(token)}">
                <input type="radio" name="accent" value="${esc(token)}" ${token === v.accent ? 'checked' : ''}>
                <span class="akd-aw-swatch__body">
                    <span class="akd-aw-swatch__dot" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
                    <span class="akd-aw-swatch__label">${esc(meta.label || token)}</span>
                </span>
            </label>`).join('');

        const template = document.createElement('template');
        template.innerHTML = `
            <form class="akd-aw-form" id="ancaCatForm" novalidate>
                ${locked ? note('Nominations have opened, so the slug, eligibility and active setting are locked.') : ''}
                <div class="akd-aw-fields">
                    ${field({ prefix: 'ancacat', name: 'name', label: 'Name', value: v.name, max: 80, attrs: 'autocomplete="off"' })}
                    ${field({ prefix: 'ancacat', name: 'slug', label: 'Slug', value: v.slug, max: 60, disabled: locked,
                        hint: isEdit ? 'Lowercase letters, numbers and hyphens.' : 'Filled in from the name until you change it.',
                        attrs: 'autocomplete="off" autocapitalize="none" spellcheck="false"' })}
                </div>
                ${radios({ name: 'eligibility', label: 'Who can be nominated', value: v.eligibility, disabled: locked,
                    options: eligibility, hint: 'This does not limit who can send a nomination.' })}
                ${textarea({ prefix: 'ancacat', name: 'description', label: 'Description', value: v.description, max: 300, rows: 3 })}
                ${field({ prefix: 'ancacat', name: 'prompt', label: 'Nomination prompt', value: v.prompt || '', max: 160,
                    hint: 'Optional. Shown to members when they nominate.', attrs: 'autocomplete="off"' })}
                <fieldset class="akd-admin-field akd-aw-fieldset" data-field="accent">
                    <legend class="akd-admin-field__label">Accent</legend>
                    <div class="akd-aw-palette">${swatches}</div>
                    <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
                </fieldset>
                ${switchField({ prefix: 'ancacat', name: 'is_active', label: 'Active',
                    text: 'Active. An inactive category is not used in this edition.', checked: v.is_active, disabled: locked })}
            </form>`;

        const form = template.content.firstElementChild;
        const nameInput = form.elements.name;
        const slugInput = form.elements.slug;
        let slugTouched = isEdit;
        let saving = false;
        let committed = false;

        slugInput.addEventListener('input', () => { slugTouched = true; });
        nameInput.addEventListener('input', () => {
            if (slugTouched) return;
            slugInput.value = slugify(nameInput.value);
            updateCounter(slugInput);
        });

        const cancel = dialogButton('Cancel', 'akd-admin-btn');
        cancel.addEventListener('click', () => modal.close());
        const submit = dialogButton(isEdit ? 'Save changes' : 'Create category', 'akd-admin-btn akd-admin-btn--primary');
        submit.type = 'submit';
        submit.setAttribute('form', form.id);
        const footer = document.createDocumentFragment();
        footer.append(cancel, submit);

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (saving) return;
            const body = collect(form);
            saving = true;
            state.busy = true;
            clearErrors(form);
            cancel.disabled = true;
            setLoading(submit, isEdit ? 'Saving...' : 'Creating...');

            try {
                const path = isEdit ? `/categories/${item.id}` : `/editions/${edition.id}/categories`;
                const result = await call(path, { method: isEdit ? 'PUT' : 'POST', body });

                if (result.success === false) {
                    showErrors(form, result);
                    return;
                }

                committed = true;
                success(result.message || 'Category saved.');
                await modal.close();
                await load(edition.id);
                onChange();
            } catch (err) {
                handleApiError(err, 'Could not save the category.');
            } finally {
                saving = false;
                state.busy = false;
                cancel.disabled = false;
                clearLoading(submit);
            }
        });

        watchCounters(form);
        const initial = JSON.stringify(collect(form));

        modal.open({
            title: isEdit ? 'Edit category' : 'New category',
            subtitle: 'Categories are what members nominate and vote in.',
            content: form,
            footer,
            size: 'lg',
            className: 'akd-aw-modal',
            initialFocus: nameInput,
            beforeClose: async () => {
                if (committed) return true;
                if (saving) return false;
                if (JSON.stringify(collect(form)) === initial) return true;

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

    async function remove(item) {
        const edition = getEdition();
        if (!edition || state.busy || !rules(edition).canCreate) return;

        const confirmed = await confirmDialog.ask({
            title: 'Delete this category?',
            message: `"${item.name}" will be deleted. This can't be undone.`,
            confirmLabel: 'Delete',
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed) return;
        state.busy = true;

        try {
            const result = await call(`/categories/${item.id}`, { method: 'DELETE', body: {} });

            if (result.success === false) {
                notifyError(result.message || 'Could not delete the category.');
                return;
            }

            success(result.message || 'Category deleted.');
            await load(edition.id);
            onChange();
        } catch (err) {
            handleApiError(err, 'Could not delete the category.');
        } finally {
            state.busy = false;
        }
    }

    panel.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-cat-action]');
        if (!trigger) return;
        const id = Number(trigger.closest('[data-id]')?.dataset.id);
        const item = state.items.find((entry) => entry.id === id);
        const action = trigger.dataset.catAction;
        const edition = getEdition();

        if (action === 'create') openForm();
        else if (action === 'open' && item && edition) rules(edition).editable ? openForm(item) : openView(item);
        else if (action === 'delete' && item) remove(item);
        else if (action === 'retry') {
            state.error = false;
            render();
        }
    });

    return { render };
}