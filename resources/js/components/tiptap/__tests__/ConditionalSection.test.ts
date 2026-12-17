import { Editor } from '@tiptap/core';
import { afterEach, describe, expect, it } from 'vitest';

import { ConditionalSection } from '../ConditionalSection';
import { EMAIL_CONTENT_EXTENSIONS } from '../emailExtensions';
import { TYPOGRAPHY_EXTENSIONS } from '../typography';

const VIP =
    '[{"connector":"and","category":"tags","mode":"any","values":["vip"]}]';
const VIP_ATTR = VIP.replaceAll('"', '&quot;');
const SEGMENT = { segment_id: 3 };

let editor: Editor;

/** The same extensions as TiptapEditor.vue in its default mode. */
const buildEditor = (content: string): Editor => {
    const el = document.createElement('div');
    document.body.appendChild(el);
    editor = new Editor({
        element: el,
        extensions: [
            ...EMAIL_CONTENT_EXTENSIONS,
            ...TYPOGRAPHY_EXTENSIONS,
            ConditionalSection,
        ],
        content,
    });

    return editor;
};

afterEach(() => {
    editor?.destroy();
    document.body.innerHTML = '';
});

describe('conditionalSection node', () => {
    it('loads a data-bm-condition div as a section with its filters', () => {
        buildEditor(`<div data-bm-condition="${VIP_ATTR}"><p>VIP</p></div>`);

        const section = editor.state.doc.firstChild!;

        expect(section.type.name).toBe('conditionalSection');
        expect(section.attrs.condition).toEqual(JSON.parse(VIP));
        expect(editor.getHTML()).toBe(
            `<div data-bm-condition="${VIP_ATTR}"><p>VIP</p></div>`,
        );
    });

    it('keeps the block and the raw value of invalid JSON', () => {
        const html =
            '<div data-bm-condition="[{&quot;broken"><p>Kept</p></div>';

        buildEditor(html);

        expect(editor.state.doc.firstChild!.attrs.condition).toBe('[{"broken');
        expect(editor.getHTML()).toBe(html);
    });

    it('wraps the block at the cursor when nothing is selected', () => {
        buildEditor('<p>One</p><p>Two</p>');
        editor.commands.setTextSelection(2);

        expect(editor.commands.setConditionalSection(SEGMENT)).toBe(true);
        expect(editor.getHTML()).toBe(
            '<div data-bm-condition="{&quot;segment_id&quot;:3}"><p>One</p></div><p>Two</p>',
        );
    });

    it('updates the condition of the section at a position', () => {
        buildEditor(`<div data-bm-condition="${VIP_ATTR}"><p>VIP</p></div>`);

        expect(editor.commands.updateConditionalSection(0, SEGMENT)).toBe(true);
        expect(editor.state.doc.firstChild!.attrs.condition).toEqual(SEGMENT);
        expect(editor.commands.updateConditionalSection(1, SEGMENT)).toBe(
            false,
        );
    });

    it('has a no-op edit hook in its storage', () => {
        buildEditor('<p>x</p>');

        expect(() =>
            editor.storage.conditionalSection.onEditRequest(0),
        ).not.toThrow();
    });
});
