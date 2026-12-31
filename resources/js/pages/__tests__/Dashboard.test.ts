import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const { stub } = vi.hoisted(() => ({
    stub: (name: string) => ({ default: { name, template: '<div />' } }),
}));

vi.mock('@inertiajs/vue3', () => ({
    // Each deferred part of the page has the name of its prop.
    Deferred: defineComponent({
        name: 'Deferred',
        props: ['data'],
        inject: ['loadedProps'],
        template: `<div :data-deferred="String(data)">
            <slot v-if="[data].flat().every((key) => loadedProps.includes(key))" />
            <slot v-else name="fallback" />
        </div>`,
    }),
    Head: defineComponent({ template: '<span />' }),
    Link: defineComponent({ template: '<a><slot /></a>' }),
    router: { visit: vi.fn() },
    usePage: () => ({ props: { auth: { user: { role: 'admin' } } } }),
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: defineComponent({ template: '<main><slot /></main>' }),
}));
vi.mock('@/components/contacts/ContactTable.vue', () => stub('ContactTable'));
vi.mock('@/components/SesPermissionBanner.vue', () =>
    stub('SesPermissionBanner'),
);
vi.mock('@/components/dashboard/SesSetupSteps.vue', () =>
    stub('SesSetupSteps'),
);

import Dashboard from '../Dashboard.vue';

const stats = {
    monthlySesCost: { emails_sent: 12500, estimated_cost: 1.25 },
    weeklyStats: {
        sent: 901,
        delivered: 902,
        unsubscribed: 903,
        clicked: 904,
        bounced: 905,
    },
};

const mountDashboard = (props: { stats?: typeof stats } = {}) =>
    mount(Dashboard, {
        props: {
            hasCredentials: true,
            hasVerifiedIdentity: true,
            pendingIdentityId: null,
            missingPermissions: [],
            sesSetup: {
                sandbox: false,
                eventsConfigured: true,
                canConfigureEvents: true,
            },
            sesQuota: { sent_last_24_hours: 42 },
            newsletterStatuses: [],
            sequenceStatuses: [],
            ...props,
        },
        global: { provide: { loadedProps: Object.keys(props) } },
    });

describe('Dashboard stats', () => {
    it('shows placeholders and the rest of the page while the stats load', () => {
        const wrapper = mountDashboard();
        const [cost, week] = wrapper.findAll('[data-deferred="stats"]');

        expect(cost.findAll('.animate-pulse')).toHaveLength(1);
        expect(week.findAll('.animate-pulse')).toHaveLength(5);
        expect(wrapper.text()).toContain('Sending quota');
        expect(wrapper.text()).not.toContain('Mails sent');
    });

    it('shows the numbers when the stats arrive', () => {
        const wrapper = mountDashboard({ stats });
        const [cost, week] = wrapper.findAll('[data-deferred="stats"]');

        expect(cost.text()).toContain((12500).toLocaleString());
        expect(cost.text()).toContain('$1.25');
        expect(week.findAll('.text-2xl').map((value) => value.text())).toEqual([
            '901',
            '902',
            '903',
            '904',
            '905',
        ]);
        expect(cost.find('.animate-pulse').exists()).toBe(false);
        expect(week.find('.animate-pulse').exists()).toBe(false);
    });
});
