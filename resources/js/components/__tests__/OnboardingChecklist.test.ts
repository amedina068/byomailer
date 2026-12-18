import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ template: '<a><slot /></a>' }),
    usePage: () => ({
        props: {
            onboardingChecklist: {
                completed: 1,
                total: 3,
                steps: [
                    {
                        key: 'aws',
                        label: 'Connect AWS',
                        completed: true,
                        href: '/a',
                    },
                    {
                        key: 'identity',
                        label: 'Add an email identity',
                        completed: false,
                        href: '/b',
                    },
                    {
                        key: 'list',
                        label: 'Create a list',
                        completed: false,
                        href: '/c',
                    },
                ],
            },
        },
    }),
}));

import OnboardingChecklist from '../OnboardingChecklist.vue';

describe('OnboardingChecklist', () => {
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

    it('names what the count tracks', () => {
        const wrapper = mount(OnboardingChecklist);
        const toggle = wrapper.get(
            'button[aria-controls="onboarding-checklist-panel"]',
        );

        expect(toggle.text()).toContain('1/3');
        expect(toggle.get('[data-test="setup-guide-count"]').text()).toBe(
            '1 of 3 setup tasks done',
        );
    });

    it('shows only the icon and the count on a narrow screen', () => {
        const wrapper = mount(OnboardingChecklist);
        const label = wrapper.get('[data-test="setup-guide-label"]');

        expect(label.text()).toBe('Setup guide');
        expect(label.classes()).toEqual(
            expect.arrayContaining(['sr-only', 'sm:not-sr-only']),
        );
    });

    it('says in the panel that the guide tracks the account setup tasks', async () => {
        const wrapper = mount(OnboardingChecklist, {
            global: { stubs: { Transition: false } },
        });

        await wrapper
            .get('button[aria-controls="onboarding-checklist-panel"]')
            .trigger('click');

        const panel = wrapper.get('#onboarding-checklist-panel');

        expect(panel.text()).toContain('1 of 3 setup tasks done');
    });
});
