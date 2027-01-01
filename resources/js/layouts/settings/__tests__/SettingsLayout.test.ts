import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const page = await vi.hoisted(async () => {
    const { reactive } = await import('vue');

    return reactive({
        url: '/settings/profile',
        props: { auth: { user: { role: 'admin' } } },
    });
});

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    }),
    usePage: () => page,
}));

import SettingsLayout from '@/layouts/settings/Layout.vue';

const subtitleOn = (url: string): string => {
    page.url = url;

    return mount(SettingsLayout).get('header p').text();
};

describe('Settings layout', () => {
    it.each([
        [
            '/settings/profile',
            'Change your name, your email address and the settings of your team.',
        ],
        ['/settings/team', 'Invite teammates and give each teammate a role.'],
        [
            '/settings/api-tokens',
            'Create the keys that other apps use to connect to your account.',
        ],
        [
            '/settings/webhooks',
            'Send email events to your own systems as they occur.',
        ],
        [
            '/settings/webhooks/3',
            'Send email events to your own systems as they occur.',
        ],
        [
            '/settings/appearance',
            'Choose the light theme, the dark theme or the theme of your system.',
        ],
    ])('says what the page on %s does', (url, subtitle) => {
        expect(subtitleOn(url)).toBe(subtitle);
    });

    it('gives each settings page its own subtitle', () => {
        const urls = [
            '/settings/profile',
            '/settings/password',
            '/settings/two-factor',
            '/settings/identities',
            '/settings/email-credentials',
            '/settings/storage',
            '/settings/team',
            '/settings/api-tokens',
            '/settings/webhooks',
            '/settings/appearance',
        ];
        const subtitles = urls.map(subtitleOn);

        expect(new Set(subtitles).size).toBe(urls.length);
        expect(subtitles).not.toContain(
            'Manage your profile and account settings',
        );
    });
});
