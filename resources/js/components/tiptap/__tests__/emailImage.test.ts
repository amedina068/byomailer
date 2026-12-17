import { Editor } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import { afterEach, describe, expect, it } from 'vitest';

import { EMAIL_IMAGE_STYLE, EmailImage } from '../emailImage';

const buildEditor = (content: string): Editor => {
    const el = document.createElement('div');
    document.body.appendChild(el);

    return new Editor({
        element: el,
        extensions: [StarterKit, EmailImage],
        content,
    });
};

describe('email image', () => {
    let editor: Editor;

    afterEach(() => {
        editor?.destroy();
        document.body.innerHTML = '';
    });

    it('saves an inline max-width style on each image', () => {
        editor = buildEditor(
            '<p>x</p><img src="https://example.com/a.png" alt="A">',
        );

        const html = editor.getHTML();

        expect(html).toContain(`style="${EMAIL_IMAGE_STYLE};"`);
        expect(html).toContain('alt="A"');
        expect(html).not.toContain('class="max-w-full');
    });

    it('adds the style to an image saved with the old Tailwind class', () => {
        editor = buildEditor(
            '<img src="https://example.com/a.png" class="max-w-full h-auto rounded-lg">',
        );

        expect(editor.getHTML()).toContain('max-width: 100%');
    });
});
