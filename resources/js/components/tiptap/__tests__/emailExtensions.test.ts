import { Editor } from '@tiptap/core';
import { afterEach, describe, expect, it } from 'vitest';

import {
    EMAIL_CONTENT_EXTENSIONS,
    EMAIL_IMAGE_STYLE,
} from '../emailExtensions';

const buildEditor = (content: string): Editor => {
    const el = document.createElement('div');
    document.body.appendChild(el);

    return new Editor({
        element: el,
        extensions: EMAIL_CONTENT_EXTENSIONS,
        content,
    });
};

describe('email content extensions', () => {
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
