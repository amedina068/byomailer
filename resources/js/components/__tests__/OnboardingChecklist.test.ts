import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const page = vi.hoisted(() => ({
    props: {
        auth: { user: { role: 'admin' } },
        onboardingChecklist: {
            completed: 1,
            total: 4,
            steps: [
                {
                    key: 'aws',
                    label: 'Connect AWS',
                    completed: true,
                    href: '/a',
                    method: 'get',
                    adminOnly: true,
                },
                {
                    key: 'identity',
                    label: 'Add an email identity',
                    completed: false,
                    href: '/b',
                    method: 'get',
                    adminOnly: true,
                },
                {
                    key: 'list',
                    label: 'Create a list',
                    completed: false,
                    href: '/c',
                    method: 'get',
                    adminOnly: false,
                },
                {
                    key: 'newsletter',
                    label: 'Send a newsletter',
                    completed: false,
                    href: '/d',
                    method: 'post',
                    adminOnly: false,
                },
            ],
        },
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: ['href', 'method', 'as'],
        template:
            '<component :is="as" :href="href" :data-method="method"><slot /></component>',
    }),
    usePage: () => page,
}));

import OnboardingChecklist from '../OnboardingChecklist.vue';

const mountOpenChecklist = async () => {
    const wrapper = mount(OnboardingChecklist, {
        global: { stubs: { Transition: false } },
    });

    await wrapper
        .get('button[aria-controls="onboarding-checklist-panel"]')
        .trigger('click');

    return wrapper;
};

const linkHrefs = (wrapper: Awaited<ReturnType<typeof mountOpenChecklist>>) =>
    wrapper.findAll('a').map((link) => link.attributes('href'));

describe('OnboardingChecklist', () => {
    beforeEach(() => {
        page.props.auth.user = { role: 'admin' };
    });

    it('tells assistive technology whether the guide is open', async () => {
        const wrapper = mount(OnboardingChecklist, {
            global: { stubs: { Transition: false } },
        });
        const toggle = wrapper.get(
            'button[aria-controls="onboarding-checklist-panel"]',
        );

        expect(toggle.attributes('aria-expanded')).toBe('false');

        await toggle.trigger('click');

        expect(toggle.attributes('aria-expanded')).toBe('true');
        expect(
            wrapper.find('button[aria-label="Close setup guide"]').exists(),
        ).toBe(true);
    });

    it('links an admin to each open step', async () => {
        const wrapper = await mountOpenChecklist();

        expect(linkHrefs(wrapper)).toEqual(['/b', '/c']);
        expect(wrapper.text()).not.toContain('Ask an admin');
    });

    it.each(['editor', 'viewer'])(
        'shows an admin-only step to a %s as text with no link',
        async (role) => {
            page.props.auth.user = { role };
            const wrapper = await mountOpenChecklist();
            const step = wrapper.get('[data-step="identity"]');

            expect(linkHrefs(wrapper)).toEqual(['/c']);
            expect(step.text()).toContain('Add an email identity');
            expect(step.text()).toContain(
                'Ask an admin of the account to do this step.',
            );
        },
    );

    it.each(['admin', 'editor'])(
        'sends a POST for the step that makes a record for an %s',
        async (role) => {
            page.props.auth.user = { role };
            const wrapper = await mountOpenChecklist();
            const button = wrapper.get('[data-step="newsletter"] button');

            expect(button.attributes('href')).toBe('/d');
            expect(button.attributes('data-method')).toBe('post');
        },
    );

    it('shows the step that makes a record to a viewer as text', async () => {
        page.props.auth.user = { role: 'viewer' };
        const step = (await mountOpenChecklist()).get(
            '[data-step="newsletter"]',
        );

        expect(step.find('button').exists()).toBe(false);
        expect(step.text()).toContain(
            'Ask an admin or an editor of the account to do this step.',
        );
    });
});
