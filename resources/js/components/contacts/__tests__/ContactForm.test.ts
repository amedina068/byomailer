import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const { formErrors } = vi.hoisted(() => ({
    formErrors: { value: {} as Record<string, string> },
}));

vi.mock('@inertiajs/vue3', () => ({
    Form: defineComponent({
        setup: () => ({ formErrors }),
        template:
            '<form><slot :errors="formErrors.value" :processing="false" /></form>',
    }),
    usePage: () => ({ props: { auth: { user: { role: 'editor' } } } }),
}));

import ContactForm from '../ContactForm.vue';

afterEach(() => {
    formErrors.value = {};
});

describe('ContactForm', () => {
    it('lets the server show the error in the page, not the browser bubble', () => {
        expect(
            mount(ContactForm).get('form').attributes('novalidate'),
        ).toBeDefined();
    });

    it('marks the email as required with the shared marker', () => {
        const label = mount(ContactForm).get('label[for="email"]');

        expect(label.find('[data-slot="required-marker"]').exists()).toBe(true);
    });

    it('links a duplicate email error to the email field', () => {
        formErrors.value = {
            email: 'A contact with this email already exists.',
        };
        const wrapper = mount(ContactForm);

        const email = wrapper.get('input#email');
        expect(email.attributes('aria-invalid')).toBe('true');
        expect(email.attributes('aria-describedby')).toBe('email-error');

        const error = wrapper.get('#email-error');
        expect(error.attributes('role')).toBe('alert');
        expect(error.text()).toBe('A contact with this email already exists.');
    });

    it('does not mark the email invalid before a submit', () => {
        expect(
            mount(ContactForm).get('input#email').attributes('aria-invalid'),
        ).toBeUndefined();
    });
});
