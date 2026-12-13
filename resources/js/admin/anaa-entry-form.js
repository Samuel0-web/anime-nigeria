// resources/js/admin/anaa-entry-form.js
// The create/edit dialog for one catalogue entry (anime, character, opening/ending, fight).
// Saved as multipart: a JSON `payload` (so numbers, nulls and the attributes object keep their types)
// plus an optional `image`. The server judges every value; attribute errors come back under one
// `attributes` key, so the type-specific controls share one error line.

import { api, handleApiError } from '../modules/api';
import { success } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { clearFieldError, setFieldError } from './form-utils';
import { refreshCounters, watchCounters } from './char-counter';
import { clearErrors, esc, field, radios, showErrors, textarea } from './anaa-ui';
import { counterMarkup } from './char-counter';

const API = '/admin/api/anaa';
const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp'];
const IMAGE_MAX_BYTES = 5 * 1024 * 1024;
const MAX_GENRES = 8;
const SEARCH_DELAY = 300;

export const TYPE_LABELS = { anime: 'Anime', character: 'Character', openingEnding: 'Opening / ending', fight: 'Fight' };
export const VALUE_LABELS = {
    male: 'Male', female: 'Female', other: 'Other', lead: 'Lead', supporting: 'Supporting',
    opening: 'Opening', ending: 'Ending', fight: 'Fight', moment: 'Moment',
};

const collapse = (text) => String(text ?? '').replace(/\s+/g, ' ').trim();

function choiceGroup({ name, label, value, options }) {
    return `
        <div class="akd-aw-filter__group" role="radiogroup" aria-label="${esc(label)}">
            <span class="akd-aw-filter__label">${esc(label)}</span>
            <div class="akd-aw-radios">
                ${options.map(([optionValue, text]) => `
                    <label class="akd-aw-radio">
                        <input type="radio" name="${name}" value="${esc(optionValue)}" ${String(optionValue) === String(value ?? '') ? 'checked' : ''}>
                        <span class="akd-aw-radio__body">${esc(text)}</span>
                    </label>`).join('')}
            </div>
        </div>`;
}

// A text input that lives inside the shared "attributes" field (no field wrapper of its own).
function attributeText({ name, label, value, max }) {
    const id = `awe-${name}`;

    return `
        <div class="akd-aw-attr">
            <div class="akd-aw-labelrow">
                <label class="akd-admin-field__label" for="${id}">${esc(label)}</label>
                ${counterMarkup(id, max)}
            </div>
            <input type="text" id="${id}" name="${name}" class="akd-admin-field__input" value="${esc(value ?? '')}"
                maxlength="${max}" data-count-max="${max}" autocomplete="off" aria-describedby="${id}-limit">
        </div>`;
}

/**
 * @param {object} options
 * @param {object} options.modal the shared modal
 * @param {object} options.vocabulary entry_types, anime_formats, genders, roles, oe_kinds, fight_kinds
 * @param {object|null} options.item the entry to edit, or null to create
 * @param {Function} options.onSaved called after a successful save
 */
export function openEntryForm({ modal, vocabulary, item = null, onSaved }) {
    const confirmDialog = useConfirmDialog();
    const isEdit = item !== null;
    const types = vocabulary.entry_types || [];
    const v = item ?? {
        entry_type: types[0] || 'anime', title: '', parent_id: null, parent_title: null, release_date: null,
        description: '', attributes: {}, image: null, image_url: null,
    };

    const template = document.createElement('template');
    template.innerHTML = `
        <form class="akd-aw-form" id="awEntryForm" novalidate>
            ${radios({ name: 'entry_type', label: 'Type', value: v.entry_type, disabled: isEdit,
                options: types.map((type) => [type, TYPE_LABELS[type] || type]),
                hint: isEdit ? 'The type cannot be changed after the entry is created.' : '' })}
            ${field({ prefix: 'awe', name: 'title', label: 'Title', value: v.title, max: 200, attrs: 'autocomplete="off"' })}
            <div data-parent-slot></div>
            <div data-type-slot></div>
            ${textarea({ prefix: 'awe', name: 'description', label: 'Description', value: v.description || '', max: 2000, rows: 3 })}

            <div class="akd-admin-field" data-field="image">
                <span class="akd-admin-field__label">Artwork <span class="akd-aw-optional">Optional</span></span>
                <div class="akd-aw-image">
                    <div class="akd-aw-image__preview" data-img-preview></div>
                    <div class="akd-aw-image__controls">
                        <input type="file" accept="image/png,image/jpeg,image/webp" hidden data-img-input aria-label="Choose artwork">
                        <div class="akd-aw-image__buttons">
                            <button type="button" class="akd-admin-btn" data-img-choose>
                                <i class="fa-regular fa-image" aria-hidden="true"></i> <span data-img-choose-label>Choose image</span>
                            </button>
                            <button type="button" class="akd-admin-btn akd-admin-btn--ghost akd-admin-btn--danger" data-img-remove hidden>Remove</button>
                        </div>
                        <p class="akd-admin-field__hint">PNG, JPG or WebP, up to 5MB. It is saved with the entry.</p>
                    </div>
                </div>
                <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
            </div>
        </form>`;

    const form = template.content.firstElementChild;
    const titleInput = form.elements.title;
    const parentSlot = form.querySelector('[data-parent-slot]');
    const typeSlot = form.querySelector('[data-type-slot]');
    const imageField = form.querySelector('[data-field="image"]');
    const preview = form.querySelector('[data-img-preview]');
    const imageInput = form.querySelector('[data-img-input]');
    const chooseLabel = form.querySelector('[data-img-choose-label]');
    const removeBtn = form.querySelector('[data-img-remove]');
    const image = { file: null, remove: false, objectUrl: null };

    let genres = Array.isArray(v.attributes?.genres) ? [...v.attributes.genres] : [];
    let parent = v.parent_id ? { id: v.parent_id, title: v.parent_title || 'Anime' } : null;
    let searchTimer = 0;
    let searchSeq = 0;
    let saving = false;
    let committed = false;

    const selectedType = () => (isEdit ? item.entry_type : form.querySelector('input[name="entry_type"]:checked')?.value);

    // ---- Type-specific controls ----------------------------------------------------------------
    function typeHtml(type, attributes, releaseDate) {
        switch (type) {
            case 'anime':
                return `
                    ${field({ prefix: 'awe', name: 'release_date', label: 'Release date', type: 'date', value: releaseDate || '',
                        hint: 'Needed before the anime can be made eligible.' })}
                    <div class="akd-admin-field akd-aw-attrs" data-field="attributes">
                        ${attributeText({ name: 'studio', label: 'Studio', value: attributes.studio, max: 100 })}
                        ${choiceGroup({ name: 'format', label: 'Format', value: attributes.format || '',
                            options: [['', 'Not set'], ...(vocabulary.anime_formats || []).map((format) => [format, format])] })}
                        <div class="akd-aw-attr">
                            <span class="akd-admin-field__label" id="awe-genres-label">Genres</span>
                            <div class="akd-aw-tags">
                                <ul class="akd-aw-tags__list" data-tag-list></ul>
                                <input type="text" class="akd-admin-field__input" data-tag-input maxlength="30"
                                    placeholder="Add a genre" aria-labelledby="awe-genres-label" autocomplete="off">
                            </div>
                            <p class="akd-admin-field__hint">Up to ${MAX_GENRES}. Press Enter or a comma to add one.</p>
                        </div>
                        <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
                    </div>`;
            case 'character':
                return `
                    <div class="akd-admin-field akd-aw-attrs" data-field="attributes">
                        ${choiceGroup({ name: 'gender', label: 'Gender', value: attributes.gender || '',
                            options: (vocabulary.genders || []).map((value) => [value, VALUE_LABELS[value] || value]) })}
                        ${choiceGroup({ name: 'role', label: 'Role', value: attributes.role || '',
                            options: (vocabulary.roles || []).map((value) => [value, VALUE_LABELS[value] || value]) })}
                        <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
                    </div>`;
            case 'openingEnding':
                return `
                    <div class="akd-admin-field akd-aw-attrs" data-field="attributes">
                        ${choiceGroup({ name: 'kind', label: 'Opening or ending', value: attributes.kind || '',
                            options: (vocabulary.oe_kinds || []).map((value) => [value, VALUE_LABELS[value] || value]) })}
                        ${attributeText({ name: 'artist', label: 'Artist', value: attributes.artist, max: 100 })}
                        <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
                    </div>`;
            case 'fight':
                return `
                    <div class="akd-admin-field akd-aw-attrs" data-field="attributes">
                        ${choiceGroup({ name: 'kind', label: 'Fight or moment', value: attributes.kind || '',
                            options: (vocabulary.fight_kinds || []).map((value) => [value, VALUE_LABELS[value] || value]) })}
                        <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
                    </div>`;
            default:
                return '';
        }
    }

    function parentHtml() {
        return `
            <div class="akd-admin-field" data-field="parent_entry_id">
                <span class="akd-admin-field__label">Anime this belongs to</span>
                <div class="akd-aw-parent" data-parent-selected hidden>
                    <span class="akd-aw-parent__title" data-parent-title></span>
                    <button type="button" class="akd-admin-btn" data-parent-change>Change</button>
                </div>
                <div class="akd-aw-picker" data-parent-search>
                    <input type="text" class="akd-admin-field__input" data-parent-input placeholder="Search anime"
                        maxlength="100" aria-label="Search anime" autocomplete="off">
                    <ul class="akd-aw-results" data-parent-results role="list"></ul>
                    <p class="akd-admin-field__hint" data-parent-status role="status" aria-live="polite"></p>
                </div>
                <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
            </div>`;
    }

    function renderTags() {
        const list = form.querySelector('[data-tag-list]');
        if (!list) return;

        list.replaceChildren(...genres.map((genre, index) => {
            const li = document.createElement('li');
            li.className = 'akd-aw-tag';
            const text = document.createElement('span');
            text.textContent = genre;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.dataset.tagRemove = String(index);
            remove.setAttribute('aria-label', `Remove ${genre}`);
            remove.innerHTML = '<i class="fa-solid fa-xmark" aria-hidden="true"></i>';
            li.append(text, remove);
            return li;
        }));
    }

    function addGenre(raw) {
        const genre = collapse(raw);
        if (!genre || genres.length >= MAX_GENRES) return;
        if (!genres.some((existing) => existing.toLowerCase() === genre.toLowerCase())) genres.push(genre);
        renderTags();
    }

    function renderParent() {
        const selected = form.querySelector('[data-parent-selected]');
        const search = form.querySelector('[data-parent-search]');
        if (!selected || !search) return;

        selected.hidden = !parent;
        search.hidden = Boolean(parent);
        if (parent) selected.querySelector('[data-parent-title]').textContent = parent.title;
    }

    async function searchParents(query) {
        const results = form.querySelector('[data-parent-results]');
        const status = form.querySelector('[data-parent-status]');
        if (!results || !status) return;

        const token = ++searchSeq;
        status.textContent = 'Searching...';

        try {
            const result = await api(`${API}/catalogue?entry_type=anime&limit=10&q=${encodeURIComponent(query)}`);
            if (token !== searchSeq) return;
            if (result.success === false) throw new Error('Request failed');
            const items = result.items || [];

            results.replaceChildren(...items.map((anime) => {
                const li = document.createElement('li');
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'akd-aw-results__item';
                button.dataset.parentId = String(anime.id);
                button.textContent = anime.title;
                li.appendChild(button);
                return li;
            }));

            status.textContent = items.length ? '' : (query ? 'No anime match.' : 'No anime in the catalogue yet. Add the anime first.');
        } catch (err) {
            if (token !== searchSeq) return;
            results.replaceChildren();
            status.textContent = "Couldn't load anime.";
        }
    }

    function renderSlots() {
        const type = selectedType();
        parentSlot.innerHTML = type === 'anime' ? '' : parentHtml();
        typeSlot.innerHTML = typeHtml(type, isEdit && type === item.entry_type ? (item.attributes || {}) : {}, isEdit ? item.release_date : null);
        renderTags();
        renderParent();
        refreshCounters(form);
        if (parentSlot.firstElementChild && !parent) searchParents('');
    }

    // ---- Slot events (delegated, so re-rendering the slots needs no rebinding) ---------------------
    form.addEventListener('input', (event) => {
        if (event.target.matches('[data-parent-input]')) {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => searchParents(collapse(event.target.value)), SEARCH_DELAY);
        }
    });

    form.addEventListener('keydown', (event) => {
        const input = event.target.closest('[data-tag-input]');
        if (!input) return;

        if (event.key === 'Enter' || event.key === ',') {
            event.preventDefault();
            addGenre(input.value);
            input.value = '';
        } else if (event.key === 'Backspace' && input.value === '' && genres.length) {
            genres.pop();
            renderTags();
        }
    });

    form.addEventListener('focusout', (event) => {
        const input = event.target.closest('[data-tag-input]');
        if (input && input.value.trim() !== '') {
            addGenre(input.value);
            input.value = '';
        }
    });

    form.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-tag-remove]');

        if (remove) {
            genres.splice(Number(remove.dataset.tagRemove), 1);
            renderTags();
            return;
        }

        const pick = event.target.closest('[data-parent-id]');

        if (pick) {
            parent = { id: Number(pick.dataset.parentId), title: pick.textContent };
            clearFieldError(form.querySelector('[data-field="parent_entry_id"]'));
            renderParent();
            return;
        }

        if (event.target.closest('[data-parent-change]')) {
            parent = null;
            renderParent();
            form.querySelector('[data-parent-input]')?.focus();
            searchParents('');
        }
    });

    form.querySelectorAll('input[name="entry_type"]').forEach((radio) => {
        radio.addEventListener('change', () => { if (radio.checked) renderSlots(); });
    });

    // ---- Image -------------------------------------------------------------------------------------
    function renderImage() {
        const existing = isEdit && !image.remove ? v.image_url : null;
        const src = image.objectUrl || existing;
        const has = Boolean(image.file || (isEdit && v.image && !image.remove));

        preview.innerHTML = src ? `<img src="${esc(src)}" alt="">` : '<i class="fa-regular fa-image" aria-hidden="true"></i>';
        chooseLabel.textContent = has ? 'Replace image' : 'Choose image';
        removeBtn.hidden = !has;
    }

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

    // ---- Payload -------------------------------------------------------------------------------------
    function readAttributes(type) {
        const text = (name) => collapse(form.querySelector(`input[name="${name}"]`)?.value);
        const radio = (name) => form.querySelector(`input[name="${name}"]:checked`)?.value ?? '';

        switch (type) {
            case 'anime': {
                const out = {};
                if (text('studio')) out.studio = text('studio');
                if (radio('format')) out.format = radio('format');
                out.genres = [...genres];
                return out;
            }
            case 'character':
                return { gender: radio('gender'), role: radio('role') };
            case 'openingEnding': {
                const out = { kind: radio('kind') };
                if (text('artist')) out.artist = text('artist');
                return out;
            }
            case 'fight':
                return { kind: radio('kind') };
            default:
                return {};
        }
    }

    function buildPayload() {
        const type = selectedType();

        return {
            entry_type: type,
            title: collapse(titleInput.value),
            parent_entry_id: type === 'anime' ? null : (parent?.id ?? null),
            description: form.elements.description.value.trim(),
            attributes: readAttributes(type),
            ...(type === 'anime' ? { release_date: form.elements.release_date?.value || null } : {}),
            ...(image.remove && !image.file ? { remove_image: true } : {}),
        };
    }

    // ---- Footer and submit -----------------------------------------------------------------------------
    const cancelBtn = document.createElement('button');
    cancelBtn.type = 'button';
    cancelBtn.className = 'akd-admin-btn';
    cancelBtn.textContent = 'Cancel';
    cancelBtn.addEventListener('click', () => modal.close());

    const saveBtn = document.createElement('button');
    saveBtn.type = 'submit';
    saveBtn.setAttribute('form', form.id);
    saveBtn.className = 'akd-admin-btn akd-admin-btn--primary';
    saveBtn.textContent = isEdit ? 'Save changes' : 'Create entry';

    const footer = document.createDocumentFragment();
    footer.append(cancelBtn, saveBtn);

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (saving) return;

        const body = new FormData();
        body.set('payload', JSON.stringify(buildPayload()));
        if (image.file) body.set('image', image.file);

        saving = true;
        clearErrors(form);
        cancelBtn.disabled = true;
        setLoading(saveBtn, isEdit ? 'Saving...' : 'Creating...');

        try {
            const result = await api(isEdit ? `${API}/catalogue/${item.id}` : `${API}/catalogue`, { method: 'POST', body });

            if (result.success === false) {
                showErrors(form, result);
                return;
            }

            committed = true;
            success(result.message || 'Entry saved.');
            await modal.close();
            onSaved?.(result.entry);
        } catch (err) {
            handleApiError(err, 'Could not save the entry.');
        } finally {
            saving = false;
            cancelBtn.disabled = false;
            clearLoading(saveBtn);
        }
    });

    watchCounters(form);
    renderSlots();
    renderImage();
    const initial = JSON.stringify(buildPayload());
    const isDirty = () => JSON.stringify(buildPayload()) !== initial || image.file !== null || image.remove;

    modal.open({
        title: isEdit ? 'Edit entry' : 'New entry',
        subtitle: 'Entries live in the catalogue and can be made eligible for any edition.',
        content: form,
        footer,
        size: 'lg',
        className: 'akd-aw-modal',
        initialFocus: titleInput,
        beforeClose: async () => {
            if (committed) {
                if (image.objectUrl) URL.revokeObjectURL(image.objectUrl);
                return true;
            }

            if (saving) return false;

            if (!isDirty()) {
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