import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';

const { auth } = vi.hoisted(() => ({
    auth: { user: { role: 'editor' } },
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    usePage: () => ({ props: { auth } }),
}));
vi.mock('@/components/TiptapEditor.vue', () => ({
    default: {
        props: { disabled: Boolean },
        template: '<div data-test="editor" :data-disabled="disabled" />',
    },
}));

import BlockForm from '../blocks/BlockForm.vue';
import ContactForm from '../contacts/ContactForm.vue';
import ListForm from '../lists/ListForm.vue';
import TemplateForm from '../templates/TemplateForm.vue';

const forms = { BlockForm, ContactForm, ListForm, TemplateForm };

afterEach(() => {
    auth.user.role = 'editor';
});

describe.each(Object.entries(forms))('%s', (_name, form) => {
    it('disables the save button for a viewer', () => {
        auth.user.role = 'viewer';
        const wrapper = mount(form);

        expect(
            wrapper.get('button[type="submit"]').attributes('disabled'),
        ).toBeDefined();

        const editor = wrapper.find('[data-test="editor"]');

        if (editor.exists()) {
            expect(editor.attributes('data-disabled')).toBe('true');
        }
    });

    it('keeps the save button enabled for an editor', () => {
        const wrapper = mount(form);

        expect(
            wrapper.get('button[type="submit"]').attributes('disabled'),
        ).toBeUndefined();
    });
});
