import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

type Checklist = {
    completed: number;
    total: number;
    hidden?: boolean;
    steps: never[];
} | null;

const { page } = vi.hoisted(() => ({
    page: {
        props: {
            onboardingChecklist: {
                completed: 4,
                total: 6,
                steps: [],
            } as Checklist,
        },
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
    Link: defineComponent({
        props: { href: String },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
}));
vi.mock('@/layouts/app/AppSidebarLayout.vue', () => ({
    default: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
}));
vi.mock('@/components/AppToaster.vue', () => ({
    default: defineComponent({ render: () => null }),
}));

import AppLayout from '../AppLayout.vue';

const mountLayout = () =>
    mount(AppLayout, { slots: { default: '<p>Page content</p>' } });

const contentWrapper = (wrapper: ReturnType<typeof mountLayout>) =>
    wrapper.get('[data-test="app-layout-content"]');

describe('AppLayout setup guide space', () => {
    afterEach(() => {
        page.props.onboardingChecklist = { completed: 4, total: 6, steps: [] };
    });

    it('keeps space under the page content while the setup guide shows', () => {
        const wrapper = mountLayout();

        expect(wrapper.text()).toContain('Setup guide');
        expect(contentWrapper(wrapper).classes()).toContain('pb-24');
    });

    it('keeps the normal padding when every setup task is done', () => {
        page.props.onboardingChecklist = { completed: 6, total: 6, steps: [] };

        const wrapper = mountLayout();

        expect(wrapper.text()).not.toContain('Setup guide');
        expect(contentWrapper(wrapper).classes()).not.toContain('pb-24');
    });

    it('keeps the normal padding when the user hid the setup guide', () => {
        page.props.onboardingChecklist = {
            completed: 4,
            total: 6,
            hidden: true,
            steps: [],
        };

        const wrapper = mountLayout();

        expect(wrapper.text()).not.toContain('Setup guide');
        expect(contentWrapper(wrapper).classes()).not.toContain('pb-24');
    });

    it('keeps the normal padding when the user has no checklist', () => {
        page.props.onboardingChecklist = null;

        const wrapper = mountLayout();

        expect(contentWrapper(wrapper).classes()).not.toContain('pb-24');
    });
});
