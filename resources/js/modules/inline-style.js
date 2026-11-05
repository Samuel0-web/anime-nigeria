// CSP-safe stand-in for style="" attributes that carry per-item values.
// Markup says data-style="width:42%;--accent:#fff". This applies it through the
// CSSOM, which CSP allows. It runs on the page, then on every node added later.
const applyTo = (el) => {
    const css = el.getAttribute('data-style');
    el.removeAttribute('data-style');

    for (const decl of (css || '').split(';')) {
        const i = decl.indexOf(':');

        if (i > 0) {
            el.style.setProperty(decl.slice(0, i).trim(), decl.slice(i + 1).trim());
        }
    }
};

const scan = (root) => {
    if (root.matches?.('[data-style]')) {
        applyTo(root);
    }

    root.querySelectorAll?.('[data-style]').forEach(applyTo);
};

export function initInlineStyles() {
    scan(document);

    new MutationObserver((records) => {
        for (const record of records) {
            record.addedNodes.forEach((node) => node.nodeType === 1 && scan(node));
        }
    }).observe(document.documentElement, { childList: true, subtree: true });
}