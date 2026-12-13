// resources/js/admin/anaa-categories.js
// Anime Awards > Setup > Categories: list, drag-and-drop order (SortableJS), create, edit and delete.
//
// Every rule is enforced by the server; the browser only disables what the server would refuse and shows
// its own messages. A category is saved as multipart: one JSON `payload` field (so numbers, booleans and
// the nested filter keep their types) plus an optional `image` file. Toast messages never include
// user-entered text; names only ever go through escapeHtml or textContent.

import Sortable from 'sortablejs';
import { api, handleApiError } from '../modules/api';
import { success, error as notifyError } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { clearFieldError, setFieldError } from './form-utils';
import { updateCounter, watchCounters } from './char-counter';
import { clearErrors, esc, field, note, radios, showErrors, switchField, textarea } from './anaa-ui';

const API = '/admin/api/anaa';
const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp'];
const IMAGE_MAX_BYTES = 5 * 1024 * 1024;
const FALLBACK_HEX = '#8f8f98';
const SAVE_DELAY = 300;
const TYPE_LABELS = { anime: 'Anime', character: 'Character', openingEnding: 'Opening / ending', fight: 'Fight' };

const FILTER_LABELS = {
    isNew: 'Only anime marked as new in this edition',
    gender: 'Gender',
    role: 'Role',
    'openingEnding.kind': 'Opening or ending',
    'fight.kind': 'Fight or moment',
};

const VALUE_LABELS = {
    male: 'Male', female: 'Female', other: 'Other', lead: 'Lead', supporting: 'Supporting',
    opening: 'Opening', ending: 'Ending', fight: 'Fight', moment: 'Moment',
};

const filterLabel = (type, key) => FILTER_LABELS[`${type}.${key}`] ?? FILTER_LABELS[key] ?? key;
const slugify = (text) => text.toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');

export function initAnaaCategories({ panel, boot, modal, getEdition }) {
    const confirmDialog = useConfirmDialog();
    const accents = boot.accents || {};
    const vocabulary = boot.vocabulary || { entry_types: [], filters: {} };
    const state = {
        items: boot.categories || [],
        loadedFor: boot.edition?.id ?? null,
        loading: false,
        error: false,
        busy: false,
        seq: 0,
    };
    let sortable = null;
    let saveTimer = 0;

    const hexFor = (token) => (/^#[0-9a-f]{6}$/i.test(accents[token]?.hex || '') ? accents[token].hex : FALLBACK_HEX);

    // What the server allows in each phase (it enforces all of this again).
    function rules(edition) {
        const readOnly = Boolean(edition?.read_only);
        const comingSoon = edition?.phase === 'coming_soon';

        return {
            readOnly,
            canCreate: !readOnly && comingSoon,
            canDelete: !readOnly && comingSoon,
            canReorder: !readOnly,
            lockStructure: readOnly || !comingSoon,
            lockOfficial: readOnly || edition?.phase === 'voting',
        };
    }

    // =========================================================================
    // List
    // =========================================================================
    function row(item, r) {
        return `
            <li class="akd-aw-cat" data-id="${item.id}" data-style="--accent:${hexFor(item.accent)}">
                <button type="button" class="akd-aw-cat__handle" data-drag-handle ${r.canReorder ? '' : 'hidden'}
                    aria-label="Reorder ${esc(item.name)}. Drag, or press the up and down arrow keys.">
                    <i class="fa-solid fa-grip-vertical" aria-hidden="true"></i>
                </button>
                <span class="akd-aw-cat__accent" aria-hidden="true"></span>
                <div class="akd-aw-cat__main">
                    <button type="button" class="akd-aw-cat__name" data-cat-action="edit">${esc(item.name)}</button>
                    ${item.blurb ? `<p class="akd-aw-cat__blurb">${esc(item.blurb)}</p>` : ''}
                </div>
                <div class="akd-aw-cat__meta">
                    <span>${esc(TYPE_LABELS[item.entry_type] || item.entry_type)}</span>
                    <span class="akd-aw-cat__limits">Shortlist ${esc(item.effective_shortlist_limit)} · Official ${esc(item.effective_official_limit)}</span>
                    ${item.featured ? '<span class="akd-aw-pill">Featured</span>' : ''}
                    ${item.is_active ? '' : '<span class="akd-aw-pill">Inactive</span>'}
                </div>
                <div class="akd-aw-cat__actions">
                    <button type="button" class="akd-aw-iconbtn" data-cat-action="edit" aria-label="Edit ${esc(item.name)}" title="Edit">
                        <i class="fa-solid fa-pen" aria-hidden="true"></i>
                    </button>
                    ${r.canDelete ? `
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
            panel.innerHTML = `
                <section class="akd-aw-card akd-aw-empty">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-tags"></i></span>
                    <h2 class="akd-aw-empty__title">No active edition</h2>
                    <p class="akd-aw-empty__text">Create an edition first, then add its categories.</p>
                    <button type="button" class="akd-admin-btn" data-action="goto-edition">Go to Edition</button>
                </section>`;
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
            panel.innerHTML = `
                <section class="akd-aw-card akd-aw-empty" role="alert">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-circle-exclamation"></i></span>
                    <h2 class="akd-aw-empty__title">Couldn't load the categories</h2>
                    <p class="akd-aw-empty__text">Check your connection and try again.</p>
                    <button type="button" class="akd-admin-btn" data-cat-action="retry">Try again</button>
                </section>`;
            return;
        }

        const r = rules(edition);
        const count = state.items.length;

        panel.innerHTML = `
            <div class="akd-aw-head">
                <div>
                    <h2 class="akd-aw-head__title">Categories</h2>
                    <p class="akd-aw-head__meta">${count} ${count === 1 ? 'category' : 'categories'}</p>
                </div>
                <div class="akd-aw-head__badges">
                    <button type="button" class="akd-admin-btn akd-admin-btn--primary" data-cat-action="create" ${r.canCreate ? '' : 'disabled'}>
                        <i class="fa-solid fa-plus" aria-hidden="true"></i> New category
                    </button>
                </div>
            </div>
            ${r.readOnly ? note('This edition is read-only.')
                : !r.canCreate ? note('Categories can only be added or deleted before nominations open. You can still edit them and change their order.')
                : ''}
            ${count ? `<ul class="akd-aw-cats" data-cat-list>${state.items.map((item) => row(item, r)).join('')}</ul>` : `
                <section class="akd-aw-card akd-aw-empty">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-tags"></i></span>
                    <h2 class="akd-aw-empty__title">No categories yet</h2>
                    <p class="akd-aw-empty__text">Add the categories members will nominate and vote in.</p>
                </section>`}`;

        const list = panel.querySelector('[data-cat-list]');

        if (list && r.canReorder) {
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
            const result = await api(`${API}/editions/${editionId}/categories`);
            if (token !== state.seq) return;
            if (result.success === false) throw new Error(result.message || 'Request failed');
            state.items = result.items || [];
            state.loadedFor = editionId;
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

    // =========================================================================
    // Reordering (saves a moment after the last move, so a run of arrow-key presses is one request)
    // =========================================================================
    function queueOrderSave(list) {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => saveOrder(list), SAVE_DELAY);
    }

    async function saveOrder(list) {
        const edition = getEdition();
        if (!edition || !list.isConnected) return;

        const ids = Array.from(list.children).map((li) => Number(li.dataset.id));
        const current = state.items.map((item) => item.id);
        if (ids.length === current.length && ids.every((id, index) => id === current[index])) return;

        try {
            const result = await api(`${API}/editions/${edition.id}/categories/order`, { method: 'PUT', body: { ids } });

            if (result.success === false) {
                notifyError(result.message || 'Could not save the order.');
                state.loadedFor = null; // the list may be out of date: fetch it again
                render();
                return;
            }

            const byId = new Map(state.items.map((item) => [item.id, item]));
            state.items = ids.map((id) => byId.get(id)).filter(Boolean);
            success(result.message || 'Order saved.');
        } catch (err) {
            handleApiError(err, 'Could not save the order.');
            render(); // puts the rows back in their saved order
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
    // Create and edit
    // =========================================================================
    function filterHtml(type, filter, locked) {
        const options = vocabulary.filters?.[type] || {};
        const keys = Object.keys(options);
        if (!keys.length) return '';

        const controls = keys.map((key) => {
            const spec = options[key];
            const label = filterLabel(type, key);

            if (spec === 'bool') {
                return `
                    <label class="akd-aw-switch">
                        <input type="checkbox" name="filter_${key}" role="switch" ${filter?.[key] === true ? 'checked' : ''}>
                        <span class="akd-aw-switch__track" aria-hidden="true"></span>
                        <span class="akd-aw-switch__text">${esc(label)}</span>
                    </label>`;
            }

            const choices = [['', 'Any'], ...spec.map((value) => [value, VALUE_LABELS[value] || value])];

            return `
                <div class="akd-aw-filter__group" role="radiogroup" aria-label="${esc(label)}">
                    <span class="akd-aw-filter__label">${esc(label)}</span>
                    <div class="akd-aw-radios">
                        ${choices.map(([value, text]) => `
                            <label class="akd-aw-radio">
                                <input type="radio" name="filter_${key}" value="${esc(value)}" ${String(filter?.[key] ?? '') === value ? 'checked' : ''}>
                                <span class="akd-aw-radio__body">${esc(text)}</span>
                            </label>`).join('')}
                    </div>
                </div>`;
        }).join('');

        return `
            <fieldset class="akd-admin-field akd-aw-fieldset" data-field="filter" ${locked ? 'disabled data-locked' : ''}>
                <legend class="akd-admin-field__label">Only include entries that match</legend>
                <div class="akd-aw-filter">${controls}</div>
                <p class="akd-admin-field__hint">Optional. Leave everything on Any to include every eligible entry of this type.</p>
                <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
            </fieldset>`;
    }

    function openForm(item = null) {
        const edition = getEdition();
        if (!edition || state.busy) return;

        const r = rules(edition);
        const isEdit = item !== null;
        if (!isEdit && !r.canCreate) return;

        const frozen = r.readOnly;
        const structureLocked = frozen || (isEdit && r.lockStructure);
        const officialLocked = frozen || (isEdit && r.lockOfficial);
        const v = item ?? {
            name: '', slug: '', entry_type: vocabulary.entry_types[0] || 'anime', filter: null, blurb: '', description: '',
            accent: Object.keys(accents)[0] || '', featured: false, is_active: true,
            shortlist_limit: null, official_limit: null, image: null, image_url: null,
        };

        const notes = [
            frozen ? 'This edition is read-only.' : '',
            !frozen && isEdit && r.lockStructure ? 'Nominations have opened, so the slug, filter, shortlist size and active setting are locked.' : '',
            !frozen && isEdit && r.lockOfficial ? 'Voting has begun, so the official nominee count is locked.' : '',
        ].filter(Boolean).map(note).join('');

        const swatches = Object.entries(accents).map(([token, meta]) => `
            <label class="akd-aw-swatch" data-style="--accent:${hexFor(token)}">
                <input type="radio" name="accent" value="${esc(token)}" ${token === v.accent ? 'checked' : ''} ${frozen ? 'disabled data-locked' : ''}>
                <span class="akd-aw-swatch__body">
                    <span class="akd-aw-swatch__dot" aria-hidden="true"><i class="fa-solid fa-check"></i></span>
                    <span class="akd-aw-swatch__label">${esc(meta.label || token)}</span>
                </span>
            </label>`).join('');

        const template = document.createElement('template');
        template.innerHTML = `
            <form class="akd-aw-form" id="awCatForm" novalidate>
                ${notes}
                <div class="akd-aw-fields">
                    ${field({ prefix: 'awcat', name: 'name', label: 'Name', value: v.name, max: 80, disabled: frozen, attrs: 'autocomplete="off"' })}
                    ${field({ prefix: 'awcat', name: 'slug', label: 'Slug', value: v.slug, max: 60, disabled: structureLocked,
                        hint: isEdit ? 'Lowercase letters, numbers and hyphens.' : 'Filled in from the name until you change it.',
                        attrs: 'autocomplete="off" autocapitalize="none" spellcheck="false"' })}
                </div>

                ${radios({ name: 'entry_type', label: 'What members choose from', value: v.entry_type, disabled: frozen || isEdit,
                    options: vocabulary.entry_types.map((type) => [type, TYPE_LABELS[type] || type]),
                    hint: isEdit ? 'The entry type cannot be changed after the category is created.' : '' })}

                <div data-filter-slot></div>

                ${textarea({ prefix: 'awcat', name: 'blurb', label: 'Blurb', value: v.blurb, max: 200, rows: 2, disabled: frozen })}
                ${textarea({ prefix: 'awcat', name: 'description', label: 'Description', value: v.description, max: 255, rows: 3, disabled: frozen })}

                <fieldset class="akd-admin-field akd-aw-fieldset" data-field="accent">
                    <legend class="akd-admin-field__label">Accent</legend>
                    <div class="akd-aw-palette">${swatches}</div>
                    <p class="akd-admin-field__hint">Sakura follows each member's own accent colour on the member pages.</p>
                    <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
                </fieldset>

                <div class="akd-aw-fields">
                    ${switchField({ prefix: 'awcat', name: 'featured', label: 'Featured', text: 'Featured category', checked: v.featured, disabled: frozen })}
                    ${switchField({ prefix: 'awcat', name: 'is_active', label: 'Active', text: 'Active. An inactive category is not used in this edition.',
                        checked: v.is_active, disabled: structureLocked })}
                </div>

                <div class="akd-aw-fields">
                    ${field({ prefix: 'awcat', name: 'shortlist_limit', label: 'Shortlist size', type: 'number',
                        value: v.shortlist_limit ?? '', disabled: structureLocked, placeholder: `Edition default (${edition.defaults.shortlist_size})`,
                        hint: 'The most candidates this category can have. Leave empty for the edition default.',
                        attrs: 'min="1" max="200" inputmode="numeric"' })}
                    ${field({ prefix: 'awcat', name: 'official_limit', label: 'Official nominees', type: 'number',
                        value: v.official_limit ?? '', disabled: officialLocked, placeholder: `Edition default (${edition.defaults.official_limit})`,
                        hint: 'How many reach the voting ballot. It cannot exceed the shortlist size.',
                        attrs: 'min="1" max="50" inputmode="numeric"' })}
                </div>

                <div class="akd-admin-field" data-field="image">
                    <span class="akd-admin-field__label">Artwork <span class="akd-aw-optional">Optional</span></span>
                    <div class="akd-aw-image">
                        <div class="akd-aw-image__preview" data-img-preview></div>
                        <div class="akd-aw-image__controls">
                            <input type="file" accept="image/png,image/jpeg,image/webp" hidden data-img-input aria-label="Choose artwork">
                            <div class="akd-aw-image__buttons">
                                <button type="button" class="akd-admin-btn" data-img-choose ${frozen ? 'disabled' : ''}>
                                    <i class="fa-regular fa-image" aria-hidden="true"></i> <span data-img-choose-label>Choose image</span>
                                </button>
                                <button type="button" class="akd-admin-btn akd-admin-btn--ghost akd-admin-btn--danger" data-img-remove hidden>Remove</button>
                            </div>
                            <p class="akd-admin-field__hint">PNG, JPG or WebP, up to 5MB. It is saved with the category.</p>
                        </div>
                    </div>
                    <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
                </div>
            </form>`;

        const form = template.content.firstElementChild;
        const nameInput = form.elements.name;
        const slugInput = form.elements.slug;
        const filterSlot = form.querySelector('[data-filter-slot]');
        const imageField = form.querySelector('[data-field="image"]');
        const preview = form.querySelector('[data-img-preview]');
        const imageInput = form.querySelector('[data-img-input]');
        const chooseLabel = form.querySelector('[data-img-choose-label]');
        const removeBtn = form.querySelector('[data-img-remove]');
        const image = { file: null, remove: false, objectUrl: null };
        let slugTouched = isEdit;
        let saving = false;
        let committed = false;
        filterSlot.innerHTML = filterHtml(v.entry_type, v.filter, structureLocked);
        const selectedType = () => (isEdit ? item.entry_type : form.querySelector('input[name="entry_type"]:checked')?.value);
        const selectedAccent = () => form.querySelector('input[name="accent"]:checked')?.value ?? '';
        const numberOrNull = (element) => {
            const raw = element.value.trim();
            if (raw === '') return null;
            const number = Number(raw);
            return Number.isFinite(number) ? number : raw;
        };

        function readFilter(type) {
            const options = vocabulary.filters?.[type] || {};
            const filter = {};

            Object.keys(options).forEach((key) => {
                if (options[key] === 'bool') {
                    if (form.querySelector(`input[name="filter_${key}"]`)?.checked) filter[key] = true;
                } else {
                    const chosen = form.querySelector(`input[name="filter_${key}"]:checked`)?.value ?? '';
                    if (chosen !== '') filter[key] = chosen;
                }
            });

            return Object.keys(filter).length ? filter : null;
        }

        function buildPayload() {
            const type = selectedType();

            return {
                name: nameInput.value.trim(),
                slug: slugInput.value.trim(),
                entry_type: type,
                filter: readFilter(type),
                blurb: form.elements.blurb.value.trim(),
                description: form.elements.description.value.trim(),
                accent: selectedAccent(),
                featured: form.elements.featured.checked,
                is_active: form.elements.is_active.checked,
                shortlist_limit: numberOrNull(form.elements.shortlist_limit),
                official_limit: numberOrNull(form.elements.official_limit),
                ...(image.remove && !image.file ? { remove_image: true } : {}),
            };
        }

        function renderImage() {
            const existing = isEdit && !image.remove ? v.image_url : null;
            const src = image.objectUrl || existing;
            const has = Boolean(image.file || (isEdit && v.image && !image.remove));
            preview.innerHTML = src ? `<img src="${esc(src)}" alt="">` : '<i class="fa-regular fa-image" aria-hidden="true"></i>';
            chooseLabel.textContent = has ? 'Replace image' : 'Choose image';
            removeBtn.hidden = !has || frozen;
        }

        // Create only: the type decides which filter options exist; the slug follows the name until edited.
        form.querySelectorAll('input[name="entry_type"]').forEach((radio) => {
            radio.addEventListener('change', () => {
                if (radio.checked) filterSlot.innerHTML = filterHtml(radio.value, null, false);
            });
        });

        slugInput.addEventListener('input', () => { slugTouched = true; });

        nameInput.addEventListener('input', () => {
            if (slugTouched) return;
            slugInput.value = slugify(nameInput.value).slice(0, 60);
            updateCounter(slugInput);
        });

        form.querySelector('[data-img-choose]').addEventListener('click', () => imageInput.click());

        imageInput.addEventListener('change', () => {
            const file = imageInput.files?.[0];
            imageInput.value = '';
            if (!file) return;
            clearFieldError(imageField);

            if (!IMAGE_TYPES.includes(file.type)) {
                setFieldError(imageField, 'Please choose a PNG, JPG or WebP image.');
                return;
            }

            if (file.size > IMAGE_MAX_BYTES) {
                setFieldError(imageField, 'Image must not exceed 5MB.');
                return;
            }

            if (image.objectUrl) URL.revokeObjectURL(image.objectUrl);
            image.file = file;
            image.remove = false;
            image.objectUrl = URL.createObjectURL(file);
            renderImage();
        });

        removeBtn.addEventListener('click', () => {
            if (image.objectUrl) URL.revokeObjectURL(image.objectUrl);
            image.file = null;
            image.objectUrl = null;
            image.remove = isEdit && Boolean(v.image);
            renderImage();
        });

        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'akd-admin-btn';
        cancelBtn.textContent = frozen ? 'Close' : 'Cancel';
        cancelBtn.addEventListener('click', () => modal.close());
        const saveBtn = document.createElement('button');
        saveBtn.type = 'submit';
        saveBtn.setAttribute('form', form.id);
        saveBtn.className = 'akd-admin-btn akd-admin-btn--primary';
        saveBtn.textContent = isEdit ? 'Save changes' : 'Create category';
        saveBtn.hidden = frozen;
        const footer = document.createDocumentFragment();
        footer.append(cancelBtn, saveBtn);

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (saving || frozen) return;
            const body = new FormData();
            body.set('payload', JSON.stringify(buildPayload()));
            if (image.file) body.set('image', image.file);
            saving = true;
            state.busy = true;
            clearErrors(form);
            cancelBtn.disabled = true;
            setLoading(saveBtn, isEdit ? 'Saving...' : 'Creating...');

            try {
                const url = isEdit ? `${API}/categories/${item.id}` : `${API}/editions/${edition.id}/categories`;
                const result = await api(url, { method: 'POST', body });

                if (result.success === false) {
                    showErrors(form, result);
                    return;
                }

                committed = true;
                success(result.message || 'Category saved.');
                await modal.close();
                await load(edition.id);
            } catch (err) {
                handleApiError(err, 'Could not save the category.');
            } finally {
                saving = false;
                state.busy = false;
                cancelBtn.disabled = false;
                clearLoading(saveBtn);
            }
        });

        watchCounters(form);
        renderImage();
        const initial = JSON.stringify(buildPayload());
        const isDirty = () => JSON.stringify(buildPayload()) !== initial || image.file !== null || image.remove;

        modal.open({
            title: isEdit ? 'Edit category' : 'New category',
            subtitle: 'Categories are what members nominate and vote in.',
            content: form,
            footer,
            size: 'lg',
            className: 'akd-aw-modal',
            initialFocus: nameInput,
            beforeClose: async () => {
                if (committed) {
                    if (image.objectUrl) URL.revokeObjectURL(image.objectUrl);
                    return true;
                }

                if (saving) return false;

                if (frozen || !isDirty()) {
                    if (image.objectUrl) URL.revokeObjectURL(image.objectUrl);
                    return true;
                }

                const discard = await confirmDialog.ask({
                    title: 'Discard changes?',
                    message: 'You have unsaved changes. Are you sure you want to discard them?',
                    confirmLabel: 'Discard',
                    cancelLabel: 'Continue Editing',
                    destructive: true,
                });

                if (discard && image.objectUrl) URL.revokeObjectURL(image.objectUrl);
                return discard;
            },
        });
    }

    // =========================================================================
    // Delete
    // =========================================================================
    async function remove(item) {
        const edition = getEdition();
        if (!edition || state.busy || !rules(edition).canDelete) return;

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
            const result = await api(`${API}/categories/${item.id}`, { method: 'DELETE', body: {} });

            if (result.success === false) {
                notifyError(result.message || 'Could not delete the category.');
                return;
            }

            success(result.message || 'Category deleted.');
            state.busy = false;
            await load(edition.id);
        } catch (err) {
            handleApiError(err, 'Could not delete the category.');
        } finally {
            state.busy = false;
        }
    }

    panel.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-cat-action]');
        if (!trigger || !panel.contains(trigger)) return;
        const id = Number(trigger.closest('[data-id]')?.dataset.id);
        const item = state.items.find((entry) => entry.id === id);

        switch (trigger.dataset.catAction) {
            case 'create':
                openForm();
                break;
            case 'edit':
                if (item) openForm(item);
                break;
            case 'delete':
                if (item) remove(item);
                break;
            case 'retry':
                state.error = false;
                render();
                break;
            default:
                break;
        }
    });

    return { render };
}