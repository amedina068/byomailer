import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const page = vi.hoisted(() => ({
    props: { auth: { user: { role: 'admin' } } },
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    }),
    usePage: () => page,
}));

import ReputationSesAccountCard from '../ReputationSesAccountCard.vue';

const mountCard = () =>
    mount(ReputationSesAccountCard, { props: { credential: null } });

describe('ReputationSesAccountCard', () => {
    beforeEach(() => {
        page.props.auth.user = { role: 'admin' };
    });

    it('links an admin with no AWS connection to the AWS credentials', () => {
        expect(mountCard().get('a').attributes('href')).toBe(
            '/settings/email-credentials',
        );
    });

    it.each(['editor', 'viewer'])(
        'tells a %s to ask an admin, with no link to the AWS credentials',
        (role) => {
            page.props.auth.user = { role };
            const wrapper = mountCard();

            expect(wrapper.find('a').exists()).toBe(false);
            expect(wrapper.text()).toContain(
                'Ask an admin of the account to connect AWS.',
            );
        },
    );
});
