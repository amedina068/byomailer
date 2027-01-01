import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const role = vi.hoisted(() => ({ value: 'admin' }));

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ template: '<a><slot /></a>' }),
    usePage: () => ({
        url: '/settings/profile',
        props: { auth: { user: { role: role.value } } },
    }),
}));

import Layout from '../Layout.vue';

const navLabels = (userRole: string) => {
    role.value = userRole;

    return mount(Layout)
        .findAll('nav a')
        .map((link) => link.text());
};

describe('Settings layout', () => {
    const adminOnlyLabels = [
        'Email identities',
        'AWS credentials',
        'Storage',
        'Webhooks',
    ];

    it('shows the admin-only settings to an admin', () => {
        const labels = navLabels('admin');

        for (const label of adminOnlyLabels) {
            expect(labels).toContain(label);
        }
    });

    it.each(['editor', 'viewer'])(
        'hides the admin-only settings from a %s',
        (userRole) => {
            const labels = navLabels(userRole);

            for (const label of adminOnlyLabels) {
                expect(labels).not.toContain(label);
            }

            expect(labels).toContain('Profile');
            expect(labels).toContain('Team');
            expect(labels).toContain('API Tokens');
        },
    );

    it('uses the product terms in the navigation', () => {
        const labels = navLabels('admin');

        expect(labels).toContain('AWS credentials');
        expect(labels).toContain('Email identities');
        expect(labels).not.toContain('Email Credentials');
    });
});
