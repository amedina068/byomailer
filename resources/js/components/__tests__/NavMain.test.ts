import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    }),
    usePage: () => ({ url: '/dashboard', props: {} }),
}));

import NavMain from '@/components/NavMain.vue';
import { SidebarProvider } from '@/components/ui/sidebar';
import { navigationDescriptions } from '@/lib/navigationDescriptions';

const items = [
    {
        title: 'Reputation',
        href: '/reputation',
        description: navigationDescriptions.reputation,
    },
    { title: 'Tags', href: '/tags' },
];

const mountNav = (open: boolean) =>
    mount(
        defineComponent({
            render: () =>
                h(SidebarProvider, { defaultOpen: open }, () =>
                    h(NavMain, { items }),
                ),
        }),
    );

describe('NavMain', () => {
    it('shows the help text of a menu item when the pointer is on it', () => {
        const link = mountNav(true).get('a[href="/reputation"]');

        expect(link.attributes('title')).toBe(
            navigationDescriptions.reputation,
        );
    });

    it('adds no help text to a menu item that has none', () => {
        const link = mountNav(true).get('a[href="/tags"]');

        expect(link.attributes('title')).toBeUndefined();
    });

    it('moves the help text into the tooltip of the collapsed menu', () => {
        const link = mountNav(false).get('a[href="/reputation"]');

        expect(link.attributes('title')).toBeUndefined();
    });
});

describe('navigationDescriptions', () => {
    it.each(['reputation', 'visual-automations', 'projects'])(
        'explains the %s menu item in plain words',
        (key) => {
            const description = navigationDescriptions[key];

            expect(description).toBeTruthy();
            expect(description).not.toMatch(/\\b(should|may|might|could)\\b|;/);
        },
    );
});
