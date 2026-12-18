import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, reactive } from 'vue';

const { post, auth } = vi.hoisted(() => ({
    post: vi.fn(() => Promise.resolve({ data: { count: 1234 } })),
    auth: { user: { role: 'editor' } },
}));

vi.mock('axios', () => ({ default: { post } }));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth } }),
    useForm: (initial: Record<string, unknown>) =>
        reactive({
            ...initial,
            processing: false,
            errors: {},
            transform() {
                return this;
            },
            put: vi.fn(),
            post: vi.fn(),
        }),
}));

vi.mock('@/routes/newsletters/contacts', () => ({
    preview: () => ({ url: '/newsletters/contacts/preview' }),
}));

vi.mock('@/routes/segments', () => ({
    store: () => ({ url: '/segments' }),
    update: (id: number) => ({ url: `/segments/${id}` }),
}));

vi.mock('@/components/newsletters/FiltersForm.vue', () => ({
    default: defineComponent({
        name: 'FiltersForm',
        props: { canEdit: Boolean },
        template: '<div />',
    }),
}));

import SegmentForm from '../SegmentForm.vue';

const baseProps = {
    lists: [],
    tags: [],
    attributeKeys: [],
};

afterEach(() => {
    post.mockClear();
    auth.user.role = 'editor';
});

describe('SegmentForm access level', () => {
    it('lets an editor save the segment', () => {
        const wrapper = mount(SegmentForm, { props: baseProps });

        expect(
            wrapper.findComponent({ name: 'FiltersForm' }).props('canEdit'),
        ).toBe(true);
    });

    it('does not let a viewer save the segment', () => {
        auth.user.role = 'viewer';
        const wrapper = mount(SegmentForm, { props: baseProps });

        expect(
            wrapper.findComponent({ name: 'FiltersForm' }).props('canEdit'),
        ).toBe(false);
    });
});

describe('SegmentForm audience count', () => {
    it('fetches and renders the matching contact count on mount', async () => {
        const wrapper = mount(SegmentForm, { props: baseProps });

        await flushPromises();

        expect(post).toHaveBeenCalledWith('/newsletters/contacts/preview', {
            filters: [],
        });
        expect(wrapper.text()).toContain('This segment currently matches');
        expect(wrapper.text()).toContain('1,234');
        expect(wrapper.text()).toContain('contacts');
    });

    it('uses the singular noun for a single matching contact', async () => {
        post.mockResolvedValueOnce({ data: { count: 1 } });

        const wrapper = mount(SegmentForm, { props: baseProps });

        await flushPromises();

        expect(wrapper.text()).toContain('1 contact.');
    });
});
