// resources/js/admin/anaa-dom.js
// DOM helpers shared by the Review & results tabs. Everything goes in through textContent, never innerHTML,
// except the shared textarea() helper, which escapes its own values.
import { textarea } from './anaa-ui';
import { setFieldError, clearFieldError } from './form-utils';
import { watchCounters, countCharacters } from './char-counter';

export const REASON_MIN = 10;
export const REASON_MAX = 500;

// The variants in use on the Overview page: the base class, and --primary.
export const BTN_PRIMARY = 'akd-admin-btn akd-admin-btn--primary';
export const BTN_SECONDARY = 'akd-admin-btn';

export const h = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
};

export const icon = (name, className = '') => {
    const node = h('i', `fa-solid fa-${name}${className ? ` ${className}` : ''}`);
    node.setAttribute('aria-hidden', 'true');
    return node;
};

export const plural = (count, one, many = `${one}s`) => `${count} ${count === 1 ? one : many}`;

export const button = (label, className, onClick) => {
    const node = h('button', className, label);
    node.type = 'button';
    node.addEventListener('click', onClick);
    return node;
};

export const badge = (label, tone = '') => h('span', `akd-aw-badge${tone ? ` akd-aw-badge--${tone}` : ''}`, label);

export function emptyCard(iconName, title, text, ...extra) {
    const card = h('section', 'akd-aw-card akd-aw-empty');
    const wrap = h('span', 'akd-aw-empty__icon');
    wrap.setAttribute('aria-hidden', 'true');
    wrap.append(icon(iconName));
    card.append(wrap, h('h2', 'akd-aw-empty__title', title), h('p', 'akd-aw-empty__text', text), ...extra);
    return card;
}

export function bannerNode() {
    const node = h('div', 'akd-aw-banner');
    node.setAttribute('role', 'alert');
    node.hidden = true;
    node.append(icon('triangle-exclamation', 'akd-aw-banner__icon'), h('p', 'akd-aw-banner__text'));
    return node;
}

export const setBanner = (node, message) => {
    node.querySelector('.akd-aw-banner__text').textContent = message;
    node.hidden = message === '';
};

// A reason textarea built from the shared textarea() helper, with its live character counter.
export function reasonField(prefix, label, hint) {
    const holder = h('div');
    holder.innerHTML = textarea({ prefix, name: 'reason', label, max: REASON_MAX, rows: 3, hint });
    watchCounters(holder);
    const wrap = holder.querySelector('[data-field]');
    return { node: holder, wrap, area: wrap.querySelector('textarea') };
}

export function reasonIsValid(field) {
    clearFieldError(field.wrap);
    const used = countCharacters(field.area.value);
    if (used >= REASON_MIN && used <= REASON_MAX) return true;
    setFieldError(field.wrap, `Give a reason of ${REASON_MIN} to ${REASON_MAX} characters.`);
    return false;
}

/**
 * A toggle button and a hidden panel with a reason field. onSubmit(field, banner, submitButton) runs when the
 * panel's button is pressed; it is responsible for validating the reason.
 */
export function reasonPanel({ id, toggleLabel, heading, text, hint, submitLabel, onSubmit }) {
    const section = h('div', 'akd-aw-section akd-aw-section--inset');
    section.hidden = true;
    const field = reasonField(id, 'Reason', hint);
    const banner = bannerNode();
    const submit = button(submitLabel, BTN_PRIMARY, () => onSubmit(field, banner, submit));
    const actions = h('div', 'akd-aw-actions');
    actions.append(submit);
    section.append(h('h3', 'akd-aw-section__title', heading), h('p', 'akd-aw-section__text', text), field.node, banner, actions);

    const toggle = button(toggleLabel, BTN_SECONDARY, () => {
        section.hidden = !section.hidden;
        toggle.setAttribute('aria-expanded', String(!section.hidden));
        if (!section.hidden) field.area.focus();
    });

    toggle.setAttribute('aria-expanded', 'false');
    return { toggle, section };
}

// A labelled checkbox in the admin check style. Returns the label and the input.
export function checkRow(text, name) {
    const label = h('label', 'akd-aw-rvchoice');
    const check = h('span', 'akd-aw-check');
    const input = h('input');
    input.type = 'checkbox';
    input.name = name;
    const box = h('span', 'akd-aw-check__box');
    box.setAttribute('aria-hidden', 'true');
    box.append(icon('check'), icon('minus'));
    check.append(input, box);
    label.append(check, h('span', '', text));
    return { label, input };
}

// A radio in the admin radio style (the body must directly follow the input). Returns the label and the input.
export function radioRow(text, name, value) {
    const label = h('label', 'akd-aw-radio');
    const input = h('input');
    input.type = 'radio';
    input.name = name;
    input.value = String(value);
    label.append(input, h('span', 'akd-aw-radio__body', text));
    return { label, input };
}