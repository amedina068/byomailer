import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const page = vi.hoisted(() => ({
    props: {
        auth: { user: { role: 'admin' } },
        onboardingChecklist: {
            completed: 1,
            total: 3,
            steps: [
                {
                    key: 'aws',
                    label: 'Connect AWS',
                    completed: true,
                    href: '/a',
                    adminOnly: true,
                },
                {
                    key: 'identity',
                    label: 'Add an email identity',
                    completed: false,
                    href: '/b',
                    adminOnly: true,
                },
                {
                    key: 'list',
                    label: 'Create a list',
                    completed: false,
                    href: '/c',
                    adminOnly: false,
                },
            ],
        },
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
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
});
