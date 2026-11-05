// resources/js/admin/help-editor.js
// Help article editor modal. Explicit Save only (no autosave, so nothing unsaved is ever public).
// Tiptap body with the note callout, Preview (server-rendered with the member sanitiser), publish/unpublish,
// and an anonymous feedback panel.
import { Editor } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import { api, handleApiError } from '../modules/api';
import { success, error as notifyError } from '../modules/toast';
import { setLoading, clearLoading } from '../modules/loading-state';
import { useModal } from '../modules/modal';
import { useConfirmDialog } from '../modules/confirm-dialog';
import { initSelect } from '../modules/select-menu';
import { collapseSpaces, setFieldError, clearFieldError, focusFirstError } from './form-utils';
import { HelpCallout } from './help-callout';

const API = '/admin/api/help';
const MAX_TAGS = 8;
const modal = useModal();
const confirmDialog = useConfirmDialog();
const countWords = (text) => (text.trim() === '' ? 0 : text.trim().split(/\s+/u).length);

function normalizeHref(value) {
    const href = value.trim();
    if (!href || /\s/.test(href)) return null;
    if (/^(https?:\/\/|mailto:|\/(?!\/)|#)/i.test(href)) return href;
    if (/^[\w-]+(\.[\w-]+)+(\/\S*)?$/.test(href)) return `https://${href}`;
    return null;
}

const TOOLS = [
    ['bold', 'fa-solid fa-bold', 'Bold'],
    ['italic', 'fa-solid fa-italic', 'Italic'],
    ['link', 'fa-solid fa-link', 'Link'],
    ['h2', null, 'Heading'],
    ['h3', null, 'Subheading'],
    ['bullet', 'fa-solid fa-list-ul', 'Bulleted list'],
    ['ordered', 'fa-solid fa-list-ol', 'Numbered list'],
    ['quote', 'fa-solid fa-quote-left', 'Quote'],
    ['callout', 'fa-solid fa-circle-info', 'Note callout'],
    ['undo', 'fa-solid fa-rotate-left', 'Undo'],
    ['redo', 'fa-solid fa-rotate-right', 'Redo'],
];

const COMMANDS = {
    bold: (e) => e.chain().focus().toggleBold().run(),
    italic: (e) => e.chain().focus().toggleItalic().run(),
    h2: (e) => e.chain().focus().toggleHeading({ level: 2 }).run(),
    h3: (e) => e.chain().focus().toggleHeading({ level: 3 }).run(),
    bullet: (e) => e.chain().focus().toggleBulletList().run(),
    ordered: (e) => e.chain().focus().toggleOrderedList().run(),
    quote: (e) => e.chain().focus().toggleBlockquote().run(),
    callout: (e) => e.chain().focus().toggleCallout().run(),
    undo: (e) => e.chain().focus().undo().run(),
    redo: (e) => e.chain().focus().redo().run(),
};

const TEMPLATE = `
<div class="akd-be__grid">
  <div class="akd-be__main">
    <div class="akd-admin-field" data-field="title">
      <label class="akd-admin-field__label" for="heTitle">Title</label>
      <input type="text" id="heTitle" class="akd-admin-field__input" maxlength="160" autocomplete="off"
        placeholder="How do I change my username?" aria-describedby="heTitle-error" data-title>
      <p class="akd-admin-field__error" id="heTitle-error" data-field-error aria-live="polite"></p>
    </div>

    <div class="akd-admin-field" data-field="description">
      <div class="akd-ann-labelrow">
        <label class="akd-admin-field__label" for="heDesc">Description</label>
        <span class="akd-ann-counter" data-desc-counter aria-hidden="true"></span>
      </div>
      <textarea id="heDesc" class="akd-admin-field__input akd-bl-textarea" maxlength="240" rows="2"
        aria-describedby="heDesc-hint heDesc-error" data-description></textarea>
      <p class="akd-admin-field__hint" id="heDesc-hint">One or two sentences shown under the title in lists and search.</p>
      <p class="akd-admin-field__error" id="heDesc-error" data-field-error aria-live="polite"></p>
    </div>

    <div class="akd-admin-field" data-field="content_html">
      <div class="akd-ann-labelrow">
        <span class="akd-admin-field__label">Article</span>
        <button type="button" class="akd-admin-btn akd-admin-btn--ghost" data-preview-toggle>Preview</button>
      </div>
      <div class="akd-be-editor">
        <div class="akd-be-toolbar" role="toolbar" aria-label="Formatting" data-toolbar data-no-sidebar-swipe></div>
        <form class="akd-be-linkbar" data-linkbar hidden novalidate>
          <input type="text" class="akd-admin-field__input" data-link-input placeholder="https://example.com" aria-label="Link address" autocomplete="off">
          <button type="submit" class="akd-admin-btn akd-admin-btn--primary">Apply</button>
          <button type="button" class="akd-admin-btn" data-link-remove hidden>Remove</button>
          <button type="button" class="akd-admin-btn akd-admin-btn--ghost" data-link-cancel>Cancel</button>
          <p class="akd-admin-field__error" data-link-error aria-live="polite"></p>
        </form>
        <div class="akd-be-host" data-editor-host data-placeholder="Start writing..."></div>
        <div class="akd-hc-preview" data-preview hidden></div>
        <div class="akd-be-stats"><span data-words>0 words</span></div>
      </div>
      <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
    </div>
  </div>

  <aside class="akd-be__side" aria-label="Article settings">
    <section class="akd-be-card">
      <h3 class="akd-be-card__title">Publishing</h3>
      <div class="akd-be-pub"><span class="akd-bl-status" data-status-pill></span><span class="akd-be-pub__note" data-status-note></span></div>
      <ul class="akd-be-check" data-checklist></ul>
    </section>

    <section class="akd-be-card">
      <h3 class="akd-be-card__title">Details</h3>
      <div class="akd-admin-field" data-field="category_id">
        <span class="akd-admin-field__label" id="heCatLabel">Category</span>
        <div class="akd-select" data-category>
          <button type="button" class="akd-admin-field__input akd-select__trigger" aria-haspopup="listbox" aria-expanded="false" aria-labelledby="heCatLabel">
            <span class="akd-select__label" data-select-label></span>
            <i class="fa-solid fa-chevron-down akd-select__chevron" aria-hidden="true"></i>
          </button>
        </div>
        <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
      </div>
      <div class="akd-admin-field" data-field="tags">
        <label class="akd-admin-field__label" for="heTags">Search tags</label>
        <input type="text" id="heTags" class="akd-admin-field__input" autocomplete="off" placeholder="username, rename, profile" data-tags>
        <p class="akd-admin-field__hint">Comma separated, up to ${MAX_TAGS}. They help members find the article in search.</p>
        <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
      </div>
      <div class="akd-admin-field" data-field="slug">
        <label class="akd-admin-field__label" for="heSlug">Address</label>
        <input type="text" id="heSlug" class="akd-admin-field__input akd-bl-mono" maxlength="120" autocomplete="off"
          autocapitalize="none" spellcheck="false" data-slug aria-describedby="heSlug-hint heSlug-error">
        <p class="akd-admin-field__hint" id="heSlug-hint" data-slug-hint></p>
        <p class="akd-admin-field__error" id="heSlug-error" data-field-error aria-live="polite"></p>
      </div>
    </section>

    <section class="akd-be-card" data-feedback-card hidden>
      <h3 class="akd-be-card__title">Member feedback</h3>
      <p class="akd-admin-field__hint" data-feedback-summary></p>
      <ul class="akd-hc-comments" data-feedback-comments></ul>
    </section>
  </aside>
</div>`;

const FOOTER = `
<div class="akd-be-footer">
  <div class="akd-be-save" data-save role="status" aria-live="polite" data-state="clean">
    <span class="akd-be-save__dot" aria-hidden="true"></span><span data-save-text></span>
  </div>
  <div class="akd-be-actions" data-actions></div>
</div>`;

/**
 * ctx: { id: number|null, categories: [{id,name,is_published}], onChange: () => void }
 */
export async function openHelpEditor(ctx = {}) {
    if (modal.isOpen()) return;
    let loaded = null;

    if (ctx.id) {
        try {
            const res = await api(`${API}/articles/${ctx.id}`);

            if (res.success === false) {
                notifyError(res.message || 'Could not open the article.');
                return;
            }

            loaded = res.article;
        } catch (err) {
            handleApiError(err, 'Could not open the article.');
            return;
        }
    }

    mount(loaded, ctx);
}

function mount(initial, ctx) {
    const categories = ctx.categories || [];
    let article = initial;
    let editor = null;
    let contentVersion = 0;
    let savedContentVersion = 0;
    let busy = false;
    let previewing = false;
    let savedAt = null;
    let words = 0;

    const snapshot = (a) => ({
        title: a?.title ?? '',
        description: a?.description ?? '',
        category_id: a?.category_id ? String(a.category_id) : '',
        tags: (a?.tags || []).join(', '),
        slug: a?.slug ?? '',
    });
    let saved = snapshot(initial);

    const root = document.createElement('div');
    root.className = 'akd-be';
    root.innerHTML = TEMPLATE;
    const footer = document.createElement('div');
    footer.innerHTML = FOOTER;
    const footerRoot = footer.firstElementChild;

    const $ = (selector) => root.querySelector(selector);
    const fields = {};
    root.querySelectorAll('[data-field]').forEach((f) => { fields[f.dataset.field] = f; });

    const titleInput = $('[data-title]');
    const descInput = $('[data-description]');
    const descCounter = $('[data-desc-counter]');
    const tagsInput = $('[data-tags]');
    const slugInput = $('[data-slug]');
    const slugHint = $('[data-slug-hint]');
    const host = $('[data-editor-host]');
    const toolbar = $('[data-toolbar]');
    const linkBar = $('[data-linkbar]');
    const linkInput = $('[data-link-input]');
    const linkError = $('[data-link-error]');
    const linkRemove = $('[data-link-remove]');
    const previewBtn = $('[data-preview-toggle]');
    const previewEl = $('[data-preview]');
    const wordsEl = $('[data-words]');
    const statusPill = $('[data-status-pill]');
    const statusNote = $('[data-status-note]');
    const checklist = $('[data-checklist]');
    const feedbackCard = $('[data-feedback-card]');
    const feedbackSummary = $('[data-feedback-summary]');
    const feedbackComments = $('[data-feedback-comments]');
    const saveEl = footerRoot.querySelector('[data-save]');
    const saveText = footerRoot.querySelector('[data-save-text]');
    const actions = footerRoot.querySelector('[data-actions]');

    // ---------------------------------------------------------------- values
    titleInput.value = saved.title;
    descInput.value = saved.description;
    tagsInput.value = saved.tags;
    slugInput.value = saved.slug;

    const categorySelect = initSelect($('[data-category]'), {
        options: categories.map((c) => ({
            value: String(c.id), label: c.is_published ? c.name : `${c.name} (hidden)`,
        })),
        value: saved.category_id,
        placeholder: 'Choose a category',
        title: 'Category',
        onChange: () => { clearFieldError(fields.category_id); touch(); },
    });

    const tagsArray = () => tagsInput.value.split(',').map(collapseSpaces).filter(Boolean);

    function values() {
        return {
            title: collapseSpaces(titleInput.value),
            description: collapseSpaces(descInput.value),
            category_id: categorySelect.getValue(),
            tags: tagsArray().join(', '),
            slug: slugInput.value.trim(),
        };
    }

    function hasPending() {
        const v = values();

        if (!article) {
            return Boolean(v.title || v.description || v.tags || v.category_id || v.slug || contentVersion > 0);
        }

        if (contentVersion !== savedContentVersion) return true;

        return ['title', 'description', 'category_id', 'tags'].some((k) => v[k] !== saved[k])
            || (v.slug !== '' && v.slug !== saved.slug);
    }

    function buildPayload() {
        const v = values();
        const payload = {
            title: v.title,
            description: v.description,
            category_id: v.category_id ? Number(v.category_id) : null,
            tags: tagsArray(),
            content_html: editor.getHTML(),
        };

        if (!article) {
            if (v.slug) payload.slug = v.slug;
        } else if (!article.slug_locked && v.slug && v.slug !== article.slug) {
            payload.slug = v.slug;
        }

        return payload;
    }

    const checks = () => [
        ['Add a title', collapseSpaces(titleInput.value).length >= 3],
        ['Write a description (10+ characters)', collapseSpaces(descInput.value).length >= 10],
        ['Choose a category', Boolean(categorySelect.getValue())],
        ['Write the article', words >= 1],
    ];
    const incomplete = () => checks().some(([, ok]) => !ok);

    // ---------------------------------------------------------------- errors and requests
    const clearErrors = () => Object.values(fields).forEach((f) => clearFieldError(f));

    function showErrors(res) {
        const unmatched = [];

        Object.entries(res.errors || {}).forEach(([key, message]) => {
            if (fields[key]) setFieldError(fields[key], message);
            else unmatched.push(message);
        });

        if (!res.errors) unmatched.push(res.message || 'Something went wrong.');
        if (unmatched.length) notifyError(unmatched[0]);
        focusFirstError(root);
    }

    /** Runs a request, shows validation errors, and returns the response or null. */
    async function request(task, fallback) {
        try {
            const res = await task();

            if (res.success === false) {
                showErrors(res);
                return null;
            }

            return res;
        } catch (err) {
            if (err?.data && (err.data.errors || err.data.message)) showErrors(err.data);
            else handleApiError(err, fallback);

            return null;
        }
    }

    // ---------------------------------------------------------------- rendering
    function renderStatus() {
        const published = article?.status === 'published';
        statusPill.className = `akd-bl-status akd-bl-status--${published ? 'published' : 'draft'}`;
        statusPill.textContent = published ? 'Published' : 'Draft';

        const category = categories.find((c) => String(c.id) === categorySelect.getValue());
        const hiddenCategory = category && !category.is_published;
        let note = published
            ? (article.published_at ? `Live since ${new Date(article.published_at).toLocaleDateString(undefined, { dateStyle: 'medium' })}` : 'Live')
            : 'Not visible to members yet';

        if (hiddenCategory) note += `. Its category is hidden, so members can't see it until you show the category.`;
        statusNote.textContent = note;

        const locked = Boolean(article?.slug_locked);
        slugInput.disabled = locked;
        slugHint.textContent = locked
            ? 'Locked: this article has been published, so its address can no longer change.'
            : 'Made from the title the first time you save. You can change it until the article is first published.';
    }

    function renderChecklist() {
        const list = checks();
        checklist.hidden = article?.status === 'published' && list.every(([, ok]) => ok);
        checklist.replaceChildren(...list.map(([label, ok]) => {
            const li = document.createElement('li');
            li.className = ok ? 'is-done' : '';
            const icon = document.createElement('i');
            icon.className = ok ? 'fa-solid fa-circle-check' : 'fa-regular fa-circle';
            icon.setAttribute('aria-hidden', 'true');
            li.append(icon, document.createTextNode(` ${label}`));
            return li;
        }));
    }

    function renderSave() {
        const time = savedAt ? savedAt.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' }) : '';
        let state = 'clean';
        let text = 'All changes saved';

        if (busy) { state = 'saving'; text = 'Working...'; }
        else if (!article) { state = hasPending() ? 'dirty' : 'clean'; text = hasPending() ? 'Unsaved changes' : 'Not saved yet'; }
        else if (hasPending()) { state = 'dirty'; text = 'Unsaved changes'; }
        else if (savedAt) { state = 'saved'; text = `Saved at ${time}`; }

        saveEl.dataset.state = state;
        saveText.textContent = text;
    }

    function renderActions() {
        actions.replaceChildren();
        const published = article?.status === 'published';

        const add = (label, cls, handler, disabled = false) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = `akd-admin-btn ${cls}`.trim();
            b.textContent = label;
            b.disabled = disabled || busy;
            b.addEventListener('click', () => handler(b));
            actions.appendChild(b);
        };

        if (published) {
            add('Unpublish', '', unpublish);
            add('Save changes', 'akd-admin-btn--primary', (b) => runPrimary(save, b, 'Saving...'),
                !hasPending() || incomplete());
        } else {
            add('Save draft', '', (b) => withBusy(save, b, 'Saving...'), Boolean(article) && !hasPending());
            add('Publish', 'akd-admin-btn--primary', (b) => runPrimary(publish, b, 'Publishing...'), incomplete());
        }
    }

    function updateUi() {
        renderStatus();
        renderChecklist();
        renderActions();
        renderSave();
    }

    function touch() { updateUi(); }

    function updateStats() {
        words = countWords(editor.getText());
        wordsEl.textContent = `${words.toLocaleString()} ${words === 1 ? 'word' : 'words'}`;
        host.classList.toggle('is-empty', editor.isEmpty);
        updateUi();
    }

    function updateToolbar() {
        const active = {
            bold: editor.isActive('bold'), italic: editor.isActive('italic'), link: editor.isActive('link'),
            h2: editor.isActive('heading', { level: 2 }), h3: editor.isActive('heading', { level: 3 }),
            bullet: editor.isActive('bulletList'), ordered: editor.isActive('orderedList'),
            quote: editor.isActive('blockquote'), callout: editor.isActive('helpCallout'),
        };

        toolbar.querySelectorAll('[data-cmd]').forEach((b) => {
            const cmd = b.dataset.cmd;
            if (cmd in active) b.setAttribute('aria-pressed', String(active[cmd]));
            if (cmd === 'undo') b.disabled = !editor.can().undo();
            if (cmd === 'redo') b.disabled = !editor.can().redo();
        });
    }

    // ---------------------------------------------------------------- actions
    /** Runs a task with the footer locked. Returns true when the task reports success. */
    async function withBusy(task, button = null, label = 'Working...') {
        if (busy) return false;
        busy = true;
        actions.querySelectorAll('button').forEach((b) => { b.disabled = true; });
        if (button) setLoading(button, label);

        let ok = false;

        try {
            ok = (await task()) !== false;
        } finally {
            busy = false;
            if (button) clearLoading(button);
            updateUi();
        }

        return ok;
    }

    /** Primary actions (Save changes / Publish) close the editor once the server accepts them. */
    async function runPrimary(task, button, label) {
        if (await withBusy(task, button, label)) modal.close();
    }

    function absorb(a, sentVersion) {
        const wasNew = !article;
        article = a;
        saved = snapshot(a);
        savedContentVersion = sentVersion;
        savedAt = new Date();
        slugInput.value = a.slug;
        feedbackCard.hidden = false;
        if (wasNew) loadFeedback();
        ctx.onChange?.();
    }

    /** Saves the form. Returns true when the server accepted it. */
    async function save() {
        clearErrors();
        const sentVersion = contentVersion;
        const payload = buildPayload();

        const res = await request(() => (article
            ? api(`${API}/articles/${article.id}`, { method: 'PUT', body: payload })
            : api(`${API}/articles`, { method: 'POST', body: payload })), 'Could not save the article.');

        if (!res) return false;
        const wasNew = !article;
        absorb(res.article, sentVersion);
        success(wasNew ? 'Draft saved.' : 'Changes saved.');
        return true;
    }

    /** Publishes the article (saving pending changes first). Returns true when it went live. */
    async function publish() {
        if (hasPending()) {
            clearErrors();
            const sentVersion = contentVersion;
            const payload = buildPayload();
            const saveRes = await request(() => (article
                ? api(`${API}/articles/${article.id}`, { method: 'PUT', body: payload })
                : api(`${API}/articles`, { method: 'POST', body: payload })), 'Could not save the article.');

            if (!saveRes) return false;
            absorb(saveRes.article, sentVersion);
        }

        const res = await request(() => api(`${API}/articles/${article.id}/publish`, { method: 'POST' }),
            'Could not publish the article.');

        if (!res) return false;
        absorb(res.article, savedContentVersion);
        success('Article published.');
        return true;
    }

    async function unpublish(button) {
        const confirmed = await confirmDialog.ask({
            title: 'Unpublish this article?',
            message: 'Members will no longer be able to open it. It goes back to drafts and keeps its address.',
            confirmLabel: 'Unpublish',
            cancelLabel: 'Cancel',
            destructive: true,
        });

        if (!confirmed) return;

        await withBusy(async () => {
            const res = await request(() => api(`${API}/articles/${article.id}/unpublish`, { method: 'POST' }),
                'Could not unpublish the article.');

            if (!res) return;
            absorb(res.article, savedContentVersion);
            success('Moved back to drafts.');
        }, button, 'Working...');
    }

    async function loadFeedback() {
        if (!article) return;
        feedbackCard.hidden = false;

        try {
            const res = await api(`${API}/articles/${article.id}/feedback`);
            if (res.success === false) return;
            const helpful = Number(res.helpful) || 0;
            const notHelpful = Number(res.not_helpful) || 0;
            feedbackSummary.textContent = helpful + notHelpful === 0
                ? 'No votes yet.'
                : `${helpful} found this helpful, ${notHelpful} did not.`;

            feedbackComments.replaceChildren(...(res.comments || []).map((c) => {
                const li = document.createElement('li');
                const p = document.createElement('p');
                p.textContent = c.comment;
                const time = document.createElement('time');
                time.dateTime = c.at || '';
                time.textContent = c.at ? new Date(c.at).toLocaleDateString(undefined, { dateStyle: 'medium' }) : '';
                li.append(p, time);
                return li;
            }));
        } catch (err) {
            feedbackSummary.textContent = 'Could not load feedback.';
        }
    }

    // ---------------------------------------------------------------- preview
    function setPreview(on) {
        previewing = on;
        host.hidden = on;
        toolbar.hidden = on;
        linkBar.hidden = true;
        previewEl.hidden = !on;
        previewBtn.textContent = on ? 'Back to editing' : 'Preview';
    }

    previewBtn.addEventListener('click', async () => {
        if (previewing) {
            setPreview(false);
            editor.commands.focus();
            return;
        }

        if (words === 0) {
            previewEl.textContent = 'Nothing to preview yet.';
            setPreview(true);
            return;
        }

        setLoading(previewBtn, 'Loading...');
        clearFieldError(fields.content_html);

        const res = await request(() => api(`${API}/preview`, { method: 'POST', body: { content_html: editor.getHTML() } }),
            'Could not build the preview.');

        clearLoading(previewBtn);
        if (!res) return;
        previewEl.innerHTML = res.html; // sanitised and decorated on the server by HelpHtml
        setPreview(true);
    });

    // ---------------------------------------------------------------- editor
    editor = new Editor({
        element: host,
        extensions: [
            StarterKit.configure({
                heading: { levels: [2, 3] },
                link: { openOnClick: false, autolink: false, linkOnPaste: true, defaultProtocol: 'https',
                    HTMLAttributes: { rel: 'noopener noreferrer', target: '_blank' } },
                underline: false, strike: false, code: false, codeBlock: false, horizontalRule: false,
            }),
            HelpCallout,
        ],
        content: initial?.content_html || '',
        editorProps: {
            attributes: { class: 'akd-be-prose', role: 'textbox', 'aria-multiline': 'true' },
        },
        onCreate: () => { updateStats(); updateToolbar(); },
        onUpdate: () => { contentVersion += 1; clearFieldError(fields.content_html); updateStats(); },
        injectNonce: document.querySelector('script[nonce]')?.nonce || undefined,
        onTransaction: updateToolbar,
    });

    const hasLink = typeof editor.commands.setLink === 'function';

    TOOLS.forEach(([cmd, icon, label]) => {
        if (cmd === 'link' && !hasLink) return;
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'akd-be-tool';
        b.dataset.cmd = cmd;
        b.setAttribute('aria-label', label);
        b.title = label;

        b.innerHTML = icon
            ? `<i class="${icon}" aria-hidden="true"></i>`
            : `<span class="akd-be-tool__text" aria-hidden="true">${cmd.toUpperCase()}</span>`;

        if (['bold', 'italic', 'link', 'h2', 'h3', 'bullet', 'ordered', 'quote', 'callout'].includes(cmd)) b.setAttribute('aria-pressed', 'false');
        toolbar.appendChild(b);
    });

    toolbar.addEventListener('mousedown', (event) => event.preventDefault()); // keep the text selection
    toolbar.addEventListener('click', (event) => {
        const b = event.target.closest('[data-cmd]');
        if (!b || b.disabled) return;

        if (b.dataset.cmd === 'link') {
            linkInput.value = editor.getAttributes('link').href || '';
            linkRemove.hidden = !linkInput.value;
            linkError.textContent = '';
            linkBar.hidden = false;
            linkInput.focus();
            linkInput.select();
            return;
        }

        COMMANDS[b.dataset.cmd]?.(editor);
    });

    linkBar.addEventListener('submit', (event) => {
        event.preventDefault();
        const href = normalizeHref(linkInput.value);

        if (!href) {
            linkError.textContent = 'Enter a valid address.';
            return;
        }

        editor.chain().focus().extendMarkRange('link').setLink({ href }).run();
        linkBar.hidden = true;
    });

    linkRemove.addEventListener('click', () => {
        editor.chain().focus().extendMarkRange('link').unsetLink().run();
        linkBar.hidden = true;
    });

    $('[data-link-cancel]').addEventListener('click', () => {
        linkBar.hidden = true;
        editor.commands.focus();
    });

    // ---------------------------------------------------------------- inputs
    const updateDescCounter = () => {
        const length = Array.from(descInput.value).length;
        descCounter.textContent = `${length} / 240`;
        descCounter.classList.toggle('is-over', length > 240);
    };

    [titleInput, descInput, tagsInput, slugInput].forEach((input) => {
        input.addEventListener('input', () => {
            const field = input.closest('[data-field]');
            if (field) clearFieldError(field);
            if (input === descInput) updateDescCounter();
            touch();
        });
    });

    updateDescCounter();
    feedbackCard.hidden = !article;
    if (article) loadFeedback();
    updateUi();

    modal.open({
        title: initial ? 'Edit article' : 'New article',
        subtitle: 'Saving a published article updates the live version straight away.',
        content: root,
        footer: footerRoot,
        size: 'default',
        className: 'akd-be-modal',
        initialFocus: titleInput,
        beforeClose: async () => {
            if (busy) return false;

            if (hasPending()) {
                const leave = await confirmDialog.ask({
                    title: 'Discard changes?',
                    message: 'You have unsaved changes. Are you sure you want to discard them?',
                    confirmLabel: 'Discard',
                    cancelLabel: 'Continue Editing',
                    destructive: true,
                });

                if (!leave) return false;
            }

            editor?.destroy();
            editor = null;
            return true;
        },
    });
}