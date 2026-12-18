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

import Newsletters from '../Newsletters.vue';

describe('Newsletters API reference', () => {
    it('renders the delete endpoint, which has an empty 204 response', () => {
        const text = mount(Newsletters, {
            global: { stubs: { CodeBlock: true, TabbedCodeBlock: true } },
        }).text();

        expect(text).toContain('Delete a draft or scheduled newsletter.');
    });

    it('says that only an invalid tag or condition returns 422', () => {
        const text = mount(Newsletters, {
            global: { stubs: { CodeBlock: true, TabbedCodeBlock: true } },
        }).text();

        expect(text).not.toContain(
            'Content that is not valid Liquid returns 422',
        );
        expect(text).toContain(
            'Only a {% %} tag that is not valid, or a condition that is not valid, returns 422.',
        );
        expect(text).toContain('Supports Liquid, for example {{ name }}.');
        expect(text).toContain('Liquid and conditional sections');
        expect(text).toContain(`<div data-bm-condition='…'>`);
        expect(text).toContain(
            'the other values still count. If no value is left, the section is hidden. In mode all or none, the deleted value hides the section. If the segment is deleted or archived, the section is hidden.',
        );
        expect(text).toContain(
            'If BYOMailer cannot read the structure of a section, that email fails and the other emails still go out.',
        );
    });
});
