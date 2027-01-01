import { readFileSync } from 'node:fs';

import { describe, expect, it } from 'vitest';

// Vitest runs from the repository root.
const editor = readFileSync('resources/js/components/TiptapEditor.vue', 'utf8');

/**
 * The email canvas of the editor is white in both themes, because the email
 * is white. The section headers inside it use the --bm-* tokens. In the dark
 * theme, those tokens gave light-grey text on the white canvas (QA S-15).
 */
describe('the email canvas of the editor', () => {
    it('keeps the light tokens inside the white canvas', () => {
        const [canvas] = editor.match(/<div\s+class="[^"]*\bbg-white\b[^"]*"/)!;

        expect(canvas).toMatch(/class="[^"]*(?<![\w:-])light\b/);
    });

    it('gives each link in the email text a 24 px high target', () => {
        const [rule] = editor.match(
            /\.tiptap-editor \.ProseMirror a \{[^}]*\}/,
        )!;

        // A link of 16 px text is 17 px high. The vertical padding of an
        // inline element adds to its box and does not move the lines.
        expect(rule).toContain('padding-block: max(4px, calc(12px - 0.5em));');
    });
});
