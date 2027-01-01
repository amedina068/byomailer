import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const page = vi.hoisted(() => ({
    props: { auth: { user: { role: 'editor' } } },
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: ['href', 'method', 'as'],
        template:
            '<component :is="as" :href="href" :data-method="method"><slot /></component>',
    }),
    usePage: () => page,
}));

import NewslettersEmptyState from '../NewslettersEmptyState.vue';

describe('NewslettersEmptyState', () => {
    it('makes a draft with a POST', () => {
        page.props.auth.user = { role: 'editor' };
        const button = mount(NewslettersEmptyState).get('button');

        expect(button.text()).toBe('Create Newsletter');
        expect(button.attributes('data-method')).toBe('post');
        expect(button.attributes('href')).toBe('/newsletters');
    });

    it('shows a viewer no button', () => {
        page.props.auth.user = { role: 'viewer' };
        const wrapper = mount(NewslettersEmptyState);

        expect(wrapper.text()).toBe('No newsletters yet.');
        expect(wrapper.find('button').exists()).toBe(false);
    });
});
