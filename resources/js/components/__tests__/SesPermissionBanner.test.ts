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

import SesPermissionBanner from '../SesPermissionBanner.vue';

const mountBanner = () =>
    mount(SesPermissionBanner, {
        props: { missingPermissions: ['ses:SendBulkEmail'] },
    });

describe('SesPermissionBanner', () => {
    beforeEach(() => {
        page.props.auth.user = { role: 'admin' };
    });

    it('links an admin to the AWS credentials', () => {
        const link = mountBanner().get('a');

        expect(link.attributes('href')).toBe('/settings/email-credentials');
        expect(link.text()).toBe('Review credentials');
    });

    it.each(['editor', 'viewer'])(
        'tells a %s to ask an admin, with no link to the AWS credentials',
        (role) => {
            page.props.auth.user = { role };
            const wrapper = mountBanner();

            expect(wrapper.find('a').exists()).toBe(false);
            expect(wrapper.text()).toContain(
                'Ask an admin of the account to update the AWS credentials.',
            );
        },
    );
});
