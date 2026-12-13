// resources/js/admin/anaa-ui.js
// Form helpers shared by the Anime Awards Setup tabs. Markup matches the other admin forms.

import { escapeHtml, setFieldError, clearFieldError, focusFirstError } from './form-utils';
import { error as notifyError } from '../modules/toast';
import { counterMarkup } from './char-counter';

export const NUMERIC = ['award_year', 'default_shortlist_size', 'default_official_limit', 'reminder_lead_hours',
    'periodic_email_days', 'duration_days'];

export const esc = (value) => escapeHtml(String(value ?? ''));

export function labelRow(id, label, max) {
    const text = `<label class="akd-admin-field__label" for="${id}">${esc(label)}</label>`;
    return max ? `<div class="akd-aw-labelrow">${text}${counterMarkup(id, max)}</div>` : text;
}

// `max` (optional) adds maxlength and the visual character counter.
export function field({ prefix = 'aw', name, label, type = 'text', value = '', hint = '', disabled = false,
    attrs = '', max = 0, placeholder = '' }) {
    const id = `${prefix}-${name}`;

    return `
        <div class="akd-admin-field" data-field="${name}">
            ${labelRow(id, label, max)}
            <div class="akd-admin-field__control">
                <input type="${type}" id="${id}" name="${name}" class="akd-admin-field__input"
                    value="${esc(value)}" ${placeholder ? `placeholder="${esc(placeholder)}"` : ''}
                    ${disabled ? 'disabled data-locked' : ''} ${attrs}
                    ${max ? `maxlength="${max}" data-count-max="${max}"` : ''}
                    aria-describedby="${id}-error${max ? ` ${id}-limit` : ''}">
            </div>
            ${hint ? `<p class="akd-admin-field__hint">${esc(hint)}</p>` : ''}
            <p class="akd-admin-field__error" id="${id}-error" data-field-error aria-live="polite"></p>
        </div>`;
}

export function textarea({ prefix = 'aw', name, label, value = '', disabled = false, max = 2000, rows = 4, hint = '' }) {
    const id = `${prefix}-${name}`;

    return `
        <div class="akd-admin-field" data-field="${name}">
            ${labelRow(id, label, max)}
            <textarea id="${id}" name="${name}" class="akd-admin-field__input akd-aw-textarea" rows="${rows}"
                maxlength="${max}" data-count-max="${max}" ${disabled ? 'disabled data-locked' : ''}
                aria-describedby="${id}-error ${id}-limit">${esc(value)}</textarea>
            ${hint ? `<p class="akd-admin-field__hint">${esc(hint)}</p>` : ''}
            <p class="akd-admin-field__error" id="${id}-error" data-field-error aria-live="polite"></p>
        </div>`;
}

export function radios({ name, label, value, options, disabled = false, hint = '' }) {
    return `
        <fieldset class="akd-admin-field akd-aw-fieldset" data-field="${name}" ${disabled ? 'disabled data-locked' : ''}>
            <legend class="akd-admin-field__label">${esc(label)}</legend>
            <div class="akd-aw-radios">
                ${options.map(([optionValue, optionLabel, optionHint]) => `
                    <label class="akd-aw-radio">
                        <input type="radio" name="${name}" value="${esc(optionValue)}" ${String(optionValue) === String(value) ? 'checked' : ''}>
                        <span class="akd-aw-radio__body">${esc(optionLabel)}${optionHint
                            ? `<span class="akd-aw-radio__hint">${esc(optionHint)}</span>` : ''}</span>
                    </label>`).join('')}
            </div>
            ${hint ? `<p class="akd-admin-field__hint">${esc(hint)}</p>` : ''}
            <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
        </fieldset>`;
}

export function switchField({ prefix = 'aw', name, label, text, checked = false, disabled = false, hint = '' }) {
    const id = `${prefix}-${name}`;

    return `
        <div class="akd-admin-field" data-field="${name}">
            <span class="akd-admin-field__label" id="${id}-label">${esc(label)}</span>
            <label class="akd-aw-switch">
                <input type="checkbox" id="${id}" name="${name}" role="switch" aria-labelledby="${id}-label"
                    ${checked ? 'checked' : ''} ${disabled ? 'disabled data-locked' : ''}>
                <span class="akd-aw-switch__track" aria-hidden="true"></span>
                <span class="akd-aw-switch__text">${esc(text)}</span>
            </label>
            ${hint ? `<p class="akd-admin-field__hint">${esc(hint)}</p>` : ''}
            <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
        </div>`;
}

export const note = (text) => `
    <div class="akd-admin-note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><p>${esc(text)}</p></div>`;

// Every control of a form as a plain object, except the ones locked on purpose (data-locked). Numbers go
// as numbers; anything that is not a number goes as typed so the server can reject it with its own message.
export function collect(form) {
    const body = {};

    Array.from(form.elements).forEach((element) => {
        if (!element.name || element.closest('[data-locked]') || element.closest('[data-aw-optional][hidden]')) return;

        if (element.type === 'checkbox') {
            body[element.name] = element.checked;
            return;
        }

        if (element.type === 'radio' && !element.checked) return;
        const raw = element.value;
        const number = Number(raw);
        body[element.name] = NUMERIC.includes(element.name) && raw.trim() !== '' && Number.isFinite(number) ? number : raw;
    });

    return body;
}

export function clearErrors(form) {
    form.querySelectorAll('[data-field]').forEach((element) => clearFieldError(element));
}

export function showErrors(form, result) {
    const unmatched = [];

    Object.entries(result.errors || {}).forEach(([key, message]) => {
        const element = form.querySelector(`[data-field="${key}"]`);
        element ? setFieldError(element, message) : unmatched.push(message);
    });

    if (!result.errors) unmatched.push(result.message || 'Could not save.');
    if (unmatched.length) notifyError(unmatched[0]);
    focusFirstError(form);
}

const dayFormat = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });

// 'YYYY-MM-DD' as a UTC calendar date, so it can never shift a day.
export const fmtDay = (ymd) => (/^\d{4}-\d{2}-\d{2}$/.test(ymd || '') ? dayFormat.format(new Date(`${ymd}T00:00:00Z`)) : '');

const instantFormat = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'UTC',
});

export function fmtInstant(iso) {
    const date = new Date(iso || '');
    return Number.isNaN(date.getTime()) ? '' : `${instantFormat.format(date)} UTC`;
}