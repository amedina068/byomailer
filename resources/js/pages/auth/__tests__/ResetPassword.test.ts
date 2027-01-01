import { mount } from '@vue/test-utils';
import { expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ template: '<span />' }),
    Form: defineComponent({
        template: '<form><slot :errors="{}" :processing="false" /></form>',
    }),
}));
vi.mock('@/layouts/AuthLayout.vue', () => ({
    default: defineComponent({ template: '<main><slot /></main>' }),
}));

import ResetPassword from '../ResetPassword.vue';

it('tells that the reset revokes the API tokens', () => {
    const page = mount(ResetPassword, {
        props: { token: 'a-token', email: 'person@example.test' },
    });

    expect(
        page.get('[data-test="reset-password-tokens-note"]').text(),
    ).toContain('revokes all your API tokens');
});
