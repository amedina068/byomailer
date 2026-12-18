import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const { formErrors } = vi.hoisted(() => ({
    formErrors: { value: {} as Record<string, string> },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ template: '<span />' }),
    Form: defineComponent({
        setup: () => ({ formErrors }),
        template:
            '<form><slot :errors="formErrors.value" :processing="false" /></form>',
    }),
    Link: defineComponent({
        props: ['href'],
        template:
            '<a :href="typeof href === \'string\' ? href : href.url"><slot /></a>',
    }),
}));
vi.mock('@/layouts/AuthLayout.vue', () => ({
    default: defineComponent({ template: '<main><slot /></main>' }),
}));

import { register } from '@/routes';

import Login from '../Login.vue';

const signUpLink = (canRegister: boolean) =>
    mount(Login, { props: { canResetPassword: true, canRegister } })
        .findAll('a')
        .find((link) => link.text() === 'Sign up');

describe('Login page', () => {
    it('links to the sign-up page when registration is open', () => {
        const link = signUpLink(true);

        expect(link).toBeDefined();
        expect(link?.attributes('href')).toBe(register().url);
    });

    it('hides the sign-up link when registration is closed', () => {
        expect(signUpLink(false)).toBeUndefined();
    });
});

describe('Login page errors', () => {
    afterEach(() => {
        formErrors.value = {};
    });

    it('announces a failed login and links it to the email field', () => {
        formErrors.value = {
            email: 'These credentials do not match our records.',
        };
        const wrapper = mount(Login, { props: { canResetPassword: true } });

        const email = wrapper.get('input#email');
        expect(email.attributes('aria-invalid')).toBe('true');
        expect(email.attributes('aria-describedby')).toBe('email-error');

        const error = wrapper.get('#email-error');
        expect(error.attributes('role')).toBe('alert');
        expect(error.text()).toBe(
            'These credentials do not match our records.',
        );
    });

    it('does not mark the fields invalid before a submit', () => {
        const wrapper = mount(Login, { props: { canResetPassword: true } });

        expect(
            wrapper.get('input#email').attributes('aria-invalid'),
        ).toBeUndefined();
        expect(
            wrapper.get('input#password').attributes('aria-invalid'),
        ).toBeUndefined();
    });
});
