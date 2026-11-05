// resources/js/admin/help-callout.js
// The Help Centre "note" callout. Serialises to <aside data-callout="note"><p>...</p></aside>, the one
// element HelpHtml/BlogHtml keep (the server rebuilds every other attribute, so the class below is editor-only).
import { Node } from '@tiptap/core';

export const HelpCallout = Node.create({
    name: 'helpCallout',
    group: 'block',
    content: 'paragraph+',
    defining: true,

    parseHTML() {
        return [{ tag: 'aside[data-callout="note"]' }];
    },

    renderHTML() {
        return ['aside', { 'data-callout': 'note', class: 'akd-be-callout' }, 0];
    },

    addCommands() {
        return {
            toggleCallout: () => ({ commands }) => commands.toggleWrap(this.name),
        };
    },
});