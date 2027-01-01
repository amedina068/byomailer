import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const routerPost = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth: { timezone: 'UTC' } } }),

    Head: defineComponent({ template: '<span />' }),
    Form: defineComponent({
        template: '<form><slot :errors="{}" :processing="false" /></form>',
    }),
    router: { post: (...args: unknown[]) => routerPost(...args) },
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: defineComponent({ template: '<main><slot /></main>' }),
}));
vi.mock('@/layouts/settings/Layout.vue', () => ({
    default: defineComponent({ template: '<section><slot /></section>' }),
}));

import UserArchiveController from '@/actions/App/Http/Controllers/Settings/UserArchiveController';

import Team from '../Team.vue';

const ConfirmDialogStub = defineComponent({
    props: ['isOpen', 'title', 'description', 'confirmLabel'],
    emits: ['confirm', 'update:isOpen'],
    template:
        '<div v-if="isOpen" data-test="confirm-dialog"><p>{{ title }}</p><p>{{ description }}</p><button data-test="confirm" @click="$emit(\'confirm\')">{{ confirmLabel }}</button></div>',
});

type Role = 'admin' | 'editor' | 'viewer';

const roleLabels: Record<Role, string> = {
    admin: 'Admin',
    editor: 'Editor',
    viewer: 'Viewer',
};

const member = (
    id: number,
    name: string,
    isCurrentUser = false,
    role: Role = 'editor',
) => ({
    id,
    uuid: `uuid-${id}`,
    name,
    email: `${name.toLowerCase()}@example.com`,
    role,
    role_label: roleLabels[role],
    invite_expires_at: null,
    archived_at: null,
    created_at: '2026-11-01T00:00:00Z',
    is_current_user: isCurrentUser,
    is_owner: false,
});

const mountPage = (
    teamMembers = [member(1, 'Owner', true), member(2, 'Sofia')],
) =>
    mount(Team, {
        props: {
            teamMembers,
            availableRoles: [
                { value: 'admin', label: 'Admin' },
                { value: 'editor', label: 'Editor' },
                { value: 'viewer', label: 'Viewer' },
            ],
            canManageTeam: true,
            inviteExpiresInHours: 24,
        },
        global: { stubs: { ConfirmDialog: ConfirmDialogStub } },
    });

describe('Team settings page', () => {
    beforeEach(() => {
        routerPost.mockReset();
    });

    it('has one h1 that names the page', () => {
        const headings = mountPage().findAll('h1');

        expect(headings).toHaveLength(1);
        expect(headings[0].text()).toBe('Team settings');
    });

    it('asks for a confirmation before it archives a member', async () => {
        const wrapper = mountPage();

        await wrapper
            .findAll('button')
            .find((b) => b.text() === 'Archive member')
            ?.trigger('click');

        expect(routerPost).not.toHaveBeenCalled();
        const dialog = wrapper.get('[data-test="confirm-dialog"]');
        expect(dialog.text()).toContain('Sofia');
        expect(dialog.text()).toContain('API tokens');

        await dialog.get('[data-test="confirm"]').trigger('click');

        expect(routerPost).toHaveBeenCalledWith(
            UserArchiveController.store.url({ teamMember: 2 }),
            {},
            expect.anything(),
        );
    });

    it('shows no role list and no archive button for the owner of the instance', () => {
        const wrapper = mountPage([
            member(1, 'Ana', true, 'admin'),
            { ...member(2, 'Olga', false, 'admin'), is_owner: true },
        ]);

        expect(wrapper.text()).toContain('Olga');
        expect(wrapper.find('select[aria-label="Role of Olga"]').exists()).toBe(
            false,
        );
        expect(wrapper.text()).not.toContain('Archive member');
    });

    it('names the member on the role select', () => {
        const labels = mountPage()
            .findAll('select[name="role"]')
            .map((select) => select.attributes('aria-label'));

        expect(labels).toContain('Role of Sofia');
    });

    it('says how long an invitation is valid', () => {
        expect(mountPage().text()).toContain(
            'An invitation expires after 24 hours.',
        );
    });

    describe('role list of each member', () => {
        const mountTeamOfEachRole = () =>
            mountPage([
                member(1, 'Owner', true, 'admin'),
                member(2, 'Ana', false, 'admin'),
                member(3, 'Sofia', false, 'editor'),
                member(4, 'Luis', false, 'viewer'),
            ]);

        const roleSelect = (
            wrapper: ReturnType<typeof mountPage>,
            name: string,
        ) =>
            wrapper.get<HTMLSelectElement>(
                `select[aria-label="Role of ${name}"]`,
            );

        const updateButton = (
            wrapper: ReturnType<typeof mountPage>,
            name: string,
        ) =>
            roleSelect(wrapper, name)
                .element.closest('form')!
                .querySelector('button[type="submit"]') as HTMLButtonElement;

        it('shows the current role of each member', () => {
            const wrapper = mountTeamOfEachRole();

            expect(roleSelect(wrapper, 'Ana').element.value).toBe('admin');
            expect(roleSelect(wrapper, 'Sofia').element.value).toBe('editor');
            expect(roleSelect(wrapper, 'Luis').element.value).toBe('viewer');
        });

        it('sends the current role when the role is not changed', () => {
            const wrapper = mountTeamOfEachRole();

            for (const [name, role] of [
                ['Ana', 'admin'],
                ['Sofia', 'editor'],
                ['Luis', 'viewer'],
            ]) {
                const form = roleSelect(wrapper, name).element.closest('form')!;

                expect(new FormData(form).get('role')).toBe(role);
            }
        });

        it('disables Update until the role changes', async () => {
            const wrapper = mountTeamOfEachRole();

            expect(updateButton(wrapper, 'Sofia').disabled).toBe(true);
            expect(updateButton(wrapper, 'Luis').disabled).toBe(true);

            await roleSelect(wrapper, 'Sofia').setValue('viewer');

            expect(updateButton(wrapper, 'Sofia').disabled).toBe(false);
            expect(
                new FormData(
                    roleSelect(wrapper, 'Sofia').element.closest('form')!,
                ).get('role'),
            ).toBe('viewer');
            expect(updateButton(wrapper, 'Luis').disabled).toBe(true);

            await roleSelect(wrapper, 'Sofia').setValue('editor');

            expect(updateButton(wrapper, 'Sofia').disabled).toBe(true);
        });

        it('disables Update again after the server saves the new role', async () => {
            const wrapper = mountTeamOfEachRole();

            await roleSelect(wrapper, 'Sofia').setValue('viewer');
            await wrapper.setProps({
                teamMembers: [
                    member(1, 'Owner', true, 'admin'),
                    member(2, 'Ana', false, 'admin'),
                    member(3, 'Sofia', false, 'viewer'),
                    member(4, 'Luis', false, 'viewer'),
                ],
            });

            expect(roleSelect(wrapper, 'Sofia').element.value).toBe('viewer');
            expect(updateButton(wrapper, 'Sofia').disabled).toBe(true);
        });
    });
});
