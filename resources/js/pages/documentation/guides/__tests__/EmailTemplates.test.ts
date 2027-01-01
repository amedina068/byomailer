import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ template: '<span />' }),
    Link: defineComponent({ template: '<a><slot /></a>' }),
    usePage: () => ({ props: { appUrl: 'https://byomailer.example' } }),
}));
vi.mock('@/layouts/documentation/DocumentationLayout.vue', () => ({
    default: defineComponent({ template: '<main><slot /></main>' }),
}));

import EmailTemplates from '../EmailTemplates.vue';

describe('Email templates guide', () => {
    it('shows the Liquid tags and the rules of the sandbox', () => {
        const text = mount(EmailTemplates).text();

        expect(text).toContain('{% if plan == "pro" %}');
        expect(text).toContain('{% for item in interests %}');
        expect(text).toContain('API, MCP, Markdown and HTML templates only');
        expect(text).toContain('output is HTML-escaped');
        expect(text).toContain(
            'A save refuses only a {% %} tag that is not valid.',
        );
        expect(text).toContain('Other text saves and sends the old way.');
    });

    it('shows the editor button and the hand-written section format', () => {
        const text = mount(EmailTemplates).text();

        expect(text).toContain('Show only to…');
        expect(text).toContain(
            'Show a VIP thank-you only to contacts with the tag vip. Contacts who match see the text. Other contacts see nothing in its place.',
        );
        expect(text).toContain('Who sees this section?');
        expect(text).toContain(
            'An email can have sections for 10 different groups of contacts at most.',
        );
        expect(text).toContain(
            'A section can be inside another section, 3 levels deep at most.',
        );
        expect(text).toContain(
            `<div data-bm-condition='[{"category":"tags","mode":"any","values":["vip"]}]'>`,
        );
        expect(text).toContain(`<div data-bm-condition='{"segment_id": 4}'>`);
        expect(text).toContain(
            'a condition in mode any skips it, and the other values still count. If no value is left, the section is hidden. In mode all or none, the deleted value hides the section. If the segment is deleted or archived, the section is hidden.',
        );
        expect(text).toContain(
            'If BYOMailer cannot read the structure of a section, that email fails and the other emails still go out.',
        );
        expect(text).toContain(
            'The error is in the content. Liquid error on line 3.',
        );
    });
});
