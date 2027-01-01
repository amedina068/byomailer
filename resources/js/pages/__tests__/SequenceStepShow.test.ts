import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const { visit, stub, auth } = vi.hoisted(() => ({
    visit: vi.fn(),
    stub: { template: '<div />' },
    auth: { timezone: 'UTC', user: { role: 'editor' } },
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => {
    const inertia = await importOriginal<typeof import('@inertiajs/vue3')>();

    return {
        ...inertia,
        Head: defineComponent({ template: '<span />' }),
        Link: defineComponent({ template: '<a><slot /></a>' }),
        router: {
            visit,
            post: vi.fn(),
            delete: vi.fn(),
            on: inertia.router.on.bind(inertia.router),
        },
        usePage: () => ({ props: { auth } }),
    };
});
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: defineComponent({ template: '<main><slot /></main>' }),
}));
vi.mock('@/components/ui/dialog', () => {
    const passThrough = defineComponent({ template: '<div><slot /></div>' });

    return {
        Dialog: defineComponent({
            props: { open: Boolean },
            template: '<div v-if="open" data-test="dialog"><slot /></div>',
        }),
        DialogClose: passThrough,
        DialogContent: passThrough,
        DialogDescription: passThrough,
        DialogFooter: passThrough,
        DialogHeader: passThrough,
        DialogTitle: passThrough,
    };
});
vi.mock('@/components/TiptapEditor.vue', () => ({ default: stub }));
vi.mock('@/components/ComplianceWarnings.vue', () => ({ default: stub }));
vi.mock('@/components/newsletters/FiltersForm.vue', () => ({ default: stub }));
vi.mock('@/components/templates/TemplatePickerModal.vue', () => ({
    default: stub,
}));
vi.mock('@/components/sequences/ConfirmStatusToggleModal.vue', () => ({
    default: stub,
}));
vi.mock('@/components/sequences/ConfirmDeleteStepModal.vue', () => ({
    default: stub,
}));

import { listenForBack } from '@/composables/useCloseOnBack';

import Show from '../sequences/steps/Show.vue';

// app.ts adds the Back listener before Inertia starts.
listenForBack();

const metrics = {
    total: 0,
    sent: 0,
    delivered: 0,
    pending: 0,
    skipped: 0,
    opened: 0,
    bounced: 0,
    unsubscribed: 0,
    complained: 0,
    delivery_rate: null,
    open_rate: null,
    unsubscribe_rate: null,
};

const mountStep = () =>
    mount(Show, {
        attachTo: document.body,
        props: {
            sequence: { id: 12, name: 'Onboarding', status: 'draft' },
            sequenceStatuses: [],
            step: {
                id: 34,
                sequence_id: 12,
                delay_days: 1,
                delay_type: 'days',
                status: 'draft',
                filters: [],
                message: {
                    id: 7,
                    subject: 'Welcome',
                    html_content: '<p>Hi</p>',
                    email_identity_id: 3,
                },
            },
            stepIndex: 0,
            emailIdentities: [{ id: 3, email: 'ana@example.com' }],
            stepStats: { contacts: 0, unsubscribed: 0, clicked: 0 },
            stepMailMetrics: metrics,
            lists: [],
            tags: [],
            topics: [],
            contactAttributes: [],
            filterNewsletters: [],
            filterCountries: [],
            filterTimezones: [],
        },
    });

let wrapper: ReturnType<typeof mountStep> | null = null;

/** Fires the Inertia `before` event of a link visit, as the router does. */
const linkVisit = (path: string): boolean =>
    document.dispatchEvent(
        new CustomEvent('inertia:before', {
            cancelable: true,
            detail: {
                visit: {
                    url: new URL(path, window.location.origin),
                    method: 'get',
                    prefetch: false,
                },
            },
        }),
    );

/**
 * Stands in for the popstate listener of Inertia, which swaps the page.
 * It captures too, so it runs in the order that it was added, as all
 * `window` listeners do in Chromium.
 */
const inertiaPopstate = vi.fn();

const dialogText = (): string | null => {
    const dialog = wrapper!.find('[data-test="dialog"]');

    return dialog.exists() ? dialog.text() : null;
};

describe('Sequence step editor leave guard', () => {
    beforeEach(() => {
        visit.mockReset();
        inertiaPopstate.mockReset();
        window.history.pushState({ page: 'sequence' }, '', '/sequences/12');
        window.history.pushState(
            { page: 'step' },
            '',
            '/sequences/12/steps/34',
        );
        window.addEventListener('popstate', inertiaPopstate, {
            capture: true,
        });
        wrapper = mountStep();
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        window.removeEventListener('popstate', inertiaPopstate, {
            capture: true,
        });
    });

    it('lets a link or Back leave a step with no unsaved changes', async () => {
        expect(linkVisit('/tags')).toBe(true);
        window.history.back();
        await wrapper!.vm.$nextTick();

        expect(inertiaPopstate).toHaveBeenCalledTimes(1);
        expect(dialogText()).toBeNull();
    });

    it('asks before a link leaves a step with unsaved changes', async () => {
        await wrapper!.find('#edit_subject').setValue('UNSAVED SUBJ');

        expect(linkVisit('/tags')).toBe(false);
        await wrapper!.vm.$nextTick();
        expect(dialogText()).toContain('Leave without saving?');

        await wrapper!
            .find('[data-test="dialog"]')
            .findAll('button')
            .find((button) => button.text() === 'Leave')!
            .trigger('click');
        expect(visit).toHaveBeenCalledWith(
            `${window.location.origin}/tags`,
            expect.anything(),
        );
    });

    it('asks before Back leaves a step with unsaved changes', async () => {
        await wrapper!.find('#edit_subject').setValue('UNSAVED SUBJ');

        window.history.back();
        await wrapper!.vm.$nextTick();

        expect(inertiaPopstate).not.toHaveBeenCalled();
        expect(window.location.pathname).toBe('/sequences/12/steps/34');
        expect(dialogText()).toContain('Leave without saving?');
    });
});

describe('Sequence step editor access level', () => {
    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        auth.user.role = 'editor';
    });

    const saveButton = () =>
        wrapper!
            .findAll('button[type="submit"]')
            .find((button) => button.text() === 'Save changes')!;

    it('disables the step save for a viewer', () => {
        auth.user.role = 'viewer';
        wrapper = mountStep();

        expect(saveButton().attributes('disabled')).toBeDefined();
    });

    it('keeps the step save enabled for an editor', () => {
        wrapper = mountStep();

        expect(saveButton().attributes('disabled')).toBeUndefined();
    });
});
