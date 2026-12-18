import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const { page, routerPost } = vi.hoisted(() => ({
    page: { props: { onboardingChecklist: null as unknown } },
    routerPost: vi.fn(),
}));

const checklist = (completed: number, hidden: boolean) => ({
    completed,
    total: 6,
    hidden,
    steps: [],
});

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ template: '<a><slot /></a>' }),
    usePage: () => page,
    router: {
        post: (...args: unknown[]) => routerPost(...args),
        flushAll: vi.fn(),
    },
}));
vi.mock('@/components/ui/dropdown-menu', () => {
    const passThrough = defineComponent({ template: '<div><slot /></div>' });

    return {
        DropdownMenuGroup: passThrough,
        DropdownMenuLabel: passThrough,
        DropdownMenuSeparator: defineComponent({ template: '<hr />' }),
        DropdownMenuItem: defineComponent({
            emits: ['select'],
            template:
                '<div role="menuitem" @click="$emit(\'select\', $event)"><slot /></div>',
        }),
    };
});
vi.mock('@/components/UserInfo.vue', () => ({
    default: defineComponent({ render: () => null }),
}));

import UserMenuContent from '../UserMenuContent.vue';

const user = {
    id: 1,
    name: 'Ana',
    email: 'ana@example.com',
} as never;

const showItem = (wrapper: ReturnType<typeof mount>) =>
    wrapper.find('[data-test="show-setup-guide"]');

describe('UserMenuContent setup guide item', () => {
    afterEach(() => {
        page.props.onboardingChecklist = null;
        routerPost.mockReset();
    });

    it('offers to show the setup guide again when the user hid it', async () => {
        page.props.onboardingChecklist = checklist(2, true);

        const wrapper = mount(UserMenuContent, { props: { user } });
        const item = showItem(wrapper);

        expect(item.exists()).toBe(true);
        expect(item.text()).toBe('Show setup guide');

        await item.trigger('click');

        expect(routerPost).toHaveBeenCalledTimes(1);
        expect(routerPost.mock.calls[0][0]).toBe('/setup-guide/show');
    });

    it('has no setup guide item when the guide is not hidden', () => {
        page.props.onboardingChecklist = checklist(2, false);

        const wrapper = mount(UserMenuContent, { props: { user } });

        expect(showItem(wrapper).exists()).toBe(false);
    });

    it('has no setup guide item when every setup task is done', () => {
        page.props.onboardingChecklist = checklist(6, true);

        const wrapper = mount(UserMenuContent, { props: { user } });

        expect(showItem(wrapper).exists()).toBe(false);
    });

    it('has no setup guide item without a checklist', () => {
        const wrapper = mount(UserMenuContent, { props: { user } });

        expect(showItem(wrapper).exists()).toBe(false);
    });
});
