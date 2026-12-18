import { readFileSync } from 'node:fs';

import { Editor } from '@tiptap/core';
import { afterEach, describe, expect, it } from 'vitest';

import { ConditionalSection } from '../ConditionalSection';
import { inlineElementDefaults } from '../elementDefaults';
import { EMAIL_CONTENT_EXTENSIONS } from '../emailExtensions';
import { TYPOGRAPHY_EXTENSIONS } from '../typography';

const VIP =
    '[{"connector":"and","category":"tags","mode":"any","values":["vip"]}]';
const VIP_ATTR = VIP.replaceAll('"', '&quot;');
const SEGMENT = { segment_id: 3 };
const SEGMENT_ATTR = '{&quot;segment_id&quot;:3}';

/** A PHPUnit test reads the same file. Keep it stable. */
const FIXTURE = readFileSync(
    'tests/Fixtures/conditional-sections.html',
    'utf8',
).replace(/\n$/, '');

let editor: Editor;
const editors: Editor[] = [];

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
    editors.push(editor);

    return editor;
};

/** Load and save, as TiptapEditor.vue does in its default mode. */
const roundTrip = (html: string): string =>
    inlineElementDefaults(buildEditor(html).getHTML());

afterEach(() => {
    editors.splice(0).forEach((item) => item.destroy());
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
            `<div data-bm-condition="${SEGMENT_ATTR}"><p>One</p></div><p>Two</p>`,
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

describe('conditionalSection round trip (success check 4)', () => {
    it('saves the fixture byte-identical after two round trips', () => {
        const first = roundTrip(FIXTURE);

        expect(first).toBe(FIXTURE);
        expect(roundTrip(first)).toBe(first);
    });

    it('reloads each section, its nesting and its filters', () => {
        buildEditor(FIXTURE);
        const conditions: unknown[] = [];
        editor.state.doc.descendants((node) => {
            if (node.type.name === 'conditionalSection') {
                conditions.push(node.attrs.condition);
            }
        });

        expect(conditions).toEqual([
            JSON.parse(VIP),
            [
                {
                    connector: 'and',
                    category: 'tags',
                    mode: 'none',
                    values: ['Tom & "Jerry" <3 🎉'],
                },
            ],
            [
                {
                    connector: 'and',
                    category: 'attributes',
                    mode: 'all',
                    values: [{ key: 'plan', operator: 'equals', value: 'pro' }],
                },
            ],
        ]);
        expect(editor.state.doc.child(1).lastChild!.type.name).toBe(
            'conditionalSection',
        );
        expect(editor.state.doc.child(2).textContent).toBe('');
    });

    it('keeps invalid JSON byte-identical after two round trips', () => {
        const first = roundTrip(
            '<div data-bm-condition="{oops &amp; &quot;"><p>x</p></div>',
        );

        expect(first).toContain('<div data-bm-condition="{oops &amp; &quot;">');
        expect(roundTrip(first)).toBe(first);
    });

    it('removes the condition through lift, keeps the text, and undo restores it', () => {
        const html = `<div data-bm-condition="${VIP_ATTR}"><p>One</p><p>Two</p></div><p>After</p>`;
        buildEditor(html);
        editor.commands.setTextSelection(3);

        expect(editor.commands.unsetConditionalSection()).toBe(true);
        expect(editor.getHTML()).toBe('<p>One</p><p>Two</p><p>After</p>');

        editor.commands.undo();

        expect(editor.getHTML()).toBe(html);
    });

    it('removes a nested condition at a position into its parent section', () => {
        buildEditor(
            `<div data-bm-condition="${VIP_ATTR}"><p>a</p><div data-bm-condition="${SEGMENT_ATTR}"><p>b</p></div></div><p>z</p>`,
        );

        expect(editor.commands.unsetConditionalSection(4)).toBe(true);
        expect(editor.getHTML()).toBe(
            `<div data-bm-condition="${VIP_ATTR}"><p>a</p><p>b</p></div><p>z</p>`,
        );
    });

    it('wraps two selected blocks in one section', () => {
        buildEditor('<p>One</p><p>Two</p><p>Three</p>');
        editor.commands.setTextSelection({ from: 2, to: 7 });

        expect(editor.commands.setConditionalSection(SEGMENT)).toBe(true);
        expect(editor.getHTML()).toBe(
            `<div data-bm-condition="${SEGMENT_ATTR}"><p>One</p><p>Two</p></div><p>Three</p>`,
        );
    });

    it('wraps a selection across a section edge around the whole section', () => {
        buildEditor(
            `<div data-bm-condition="${VIP_ATTR}"><p>In</p></div><p>Out</p><p>End</p>`,
        );
        editor.commands.setTextSelection({ from: 2, to: 8 });

        expect(editor.commands.setConditionalSection(SEGMENT)).toBe(true);
        expect(editor.getHTML()).toBe(
            `<div data-bm-condition="${SEGMENT_ATTR}"><div data-bm-condition="${VIP_ATTR}"><p>In</p></div><p>Out</p></div><p>End</p>`,
        );
    });
});
