import { router as coreRouter } from '@inertiajs/core';
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, ref } from 'vue';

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
        router: {
            visit,
            post: vi.fn(),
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
vi.mock('@/composables/useAudienceCount', () => ({
    useAudienceCount: () => ({
        count: ref(42),
        loading: ref(false),
        fetch: vi.fn(),
        schedule: vi.fn(),
    }),
}));

vi.mock('@/components/TiptapEditor.vue', () => ({ default: stub }));
vi.mock('@/components/ComplianceWarnings.vue', () => ({ default: stub }));
vi.mock('@/components/newsletters/TargetingForm.vue', () => ({
    default: stub,
}));
vi.mock('@/components/templates/TemplatePickerModal.vue', () => ({
    default: stub,
}));
vi.mock('@/components/projects/ProjectMultiSelect.vue', () => ({
    default: stub,
}));

import { listenForBack } from '@/composables/useCloseOnBack';

import Create from '../newsletters/Create.vue';

// app.ts adds the Back listener before Inertia starts.
listenForBack();

let mounted: { unmount: () => void } | null = null;

const savedDraft = {
    id: 5,
    title: 'April update',
    status: 'draft',
    subject: 'Hello',
    html_content: '<p>Hi</p>',
    email_identity_id: 3,
    filters: [],
};

const mountWizard = (
    initialStep: 'content' | 'schedule',
    draftNewsletter: typeof savedDraft | null = savedDraft,
) => {
    const wrapper = mount(Create, {
        attachTo: document.body,
        props: {
            lists: [],
            segments: [],
            emailIdentities: [{ id: 3, email: 'ana@example.com', name: 'Ana' }],
            tags: [],
            contactAttributes: [],
            initialStep,
            draftNewsletter,
            defaultTitle: 'Untitled newsletter',
        },
    });
    mounted = wrapper;

    return wrapper;
};

type Wrapper = ReturnType<typeof mountWizard>;

const stepButton = (wrapper: Wrapper, title: string) =>
    wrapper.findAll('button').find((button) => button.text().endsWith(title))!;

const dialogButton = (wrapper: Wrapper, label: string) =>
    wrapper
        .find('[data-test="dialog"]')
        .findAll('button')
        .find((button) => button.text() === label)!;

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
                    replace: false,
                    preserveScroll: false,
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

describe('Newsletter wizard', () => {
    beforeEach(() => {
        visit.mockReset();
        inertiaPopstate.mockReset();
        window.history.pushState({ page: 'dashboard' }, '', '/dashboard');
        window.history.pushState(
            { page: 'content' },
            '',
            '/newsletters/5/content',
        );
        window.addEventListener('popstate', inertiaPopstate, {
            capture: true,
        });
    });

    afterEach(() => {
        mounted?.unmount();
        mounted = null;
        auth.user.role = 'editor';
        window.removeEventListener('popstate', inertiaPopstate, {
            capture: true,
        });
    });

    it('disables the content save and fields for a viewer', () => {
        auth.user.role = 'viewer';
        const wrapper = mountWizard('content');

        const save = wrapper
            .findAll('button[type="submit"]')
            .find((button) => button.text() === 'Save and continue')!;

        expect(save.attributes('disabled')).toBeDefined();
        expect(wrapper.find('#subject').attributes('disabled')).toBeDefined();
    });

    it('keeps the content save enabled for an editor', () => {
        const wrapper = mountWizard('content');

        const save = wrapper
            .findAll('button[type="submit"]')
            .find((button) => button.text() === 'Save and continue')!;

        expect(save.attributes('disabled')).toBeUndefined();
    });

    it('opens another step at once when the step has no unsaved changes', async () => {
        const wrapper = mountWizard('content');

        await stepButton(wrapper, 'Audience').trigger('click');

        expect(visit).toHaveBeenCalledWith('/newsletters/5/filters');
    });

    it('asks before it leaves a step with unsaved changes', async () => {
        const wrapper = mountWizard('content');

        await wrapper.find('#subject').setValue('Hello again');
        await stepButton(wrapper, 'Audience').trigger('click');

        expect(visit).not.toHaveBeenCalled();
        expect(wrapper.find('[data-test="dialog"]').text()).toContain(
            'Leave without saving?',
        );

        await dialogButton(wrapper, 'Stay').trigger('click');
        expect(visit).not.toHaveBeenCalled();
        expect(
            (wrapper.find('#subject').element as HTMLInputElement).value,
        ).toBe('Hello again');

        await stepButton(wrapper, 'Audience').trigger('click');
        await dialogButton(wrapper, 'Leave').trigger('click');
        expect(visit).toHaveBeenCalledWith('/newsletters/5/filters');
    });

    it('asks before a sidebar link leaves a step with unsaved changes', async () => {
        const wrapper = mountWizard('content');

        await wrapper.find('#subject').setValue('UNSAVED SUBJ');

        expect(linkVisit('/tags')).toBe(false);
        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-test="dialog"]').text()).toContain(
            'Leave without saving?',
        );

        await dialogButton(wrapper, 'Stay').trigger('click');
        expect(visit).not.toHaveBeenCalled();
        expect(
            (wrapper.find('#subject').element as HTMLInputElement).value,
        ).toBe('UNSAVED SUBJ');

        expect(linkVisit('/tags')).toBe(false);
        await wrapper.vm.$nextTick();
        await dialogButton(wrapper, 'Leave').trigger('click');
        expect(visit).toHaveBeenCalledWith(
            `${window.location.origin}/tags`,
            expect.objectContaining({ replace: false }),
        );
    });

    it('lets a sidebar link leave a step with no unsaved changes', async () => {
        const wrapper = mountWizard('content');

        expect(linkVisit('/tags')).toBe(true);
        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-test="dialog"]').exists()).toBe(false);
    });

    it('lets the step save its changes', async () => {
        const wrapper = mountWizard('content');

        await wrapper.find('#subject').setValue('UNSAVED SUBJ');

        const save = new CustomEvent('inertia:before', {
            cancelable: true,
            detail: {
                visit: {
                    url: new URL(
                        '/newsletters/5/content',
                        window.location.origin,
                    ),
                    method: 'patch',
                },
            },
        });

        expect(document.dispatchEvent(save)).toBe(true);
    });

    it('asks before Back leaves a step with unsaved changes', async () => {
        const wrapper = mountWizard('content');

        await wrapper.find('#subject').setValue('UNSAVED SUBJ');
        window.history.back();
        await wrapper.vm.$nextTick();

        expect(inertiaPopstate).not.toHaveBeenCalled();
        expect(window.location.pathname).toBe('/newsletters/5/content');
        expect(wrapper.find('[data-test="dialog"]').text()).toContain(
            'Leave without saving?',
        );

        await dialogButton(wrapper, 'Leave').trigger('click');

        expect(inertiaPopstate).toHaveBeenCalledTimes(1);
        expect(window.location.pathname).toBe('/dashboard');
    });

    it('lets Back leave a step with no unsaved changes', async () => {
        const wrapper = mountWizard('content');

        window.history.back();
        await wrapper.vm.$nextTick();

        expect(inertiaPopstate).toHaveBeenCalledTimes(1);
        expect(window.location.pathname).toBe('/dashboard');
        expect(wrapper.find('[data-test="dialog"]').exists()).toBe(false);
    });

    it.each(['content', 'schedule'] as const)(
        'titles a saved newsletter "Edit newsletter" on the %s step',
        (initialStep) => {
            const wrapper = mountWizard(initialStep);

            expect(wrapper.get('h1').text()).toBe('Edit newsletter');
            expect(wrapper.text()).not.toContain('Create newsletter');
        },
    );

    it('titles a new draft with no content "Create newsletter"', () => {
        const wrapper = mountWizard('content', {
            ...savedDraft,
            title: 'Untitled newsletter',
            subject: '',
            html_content: '',
        });

        expect(wrapper.get('h1').text()).toBe('Create newsletter');
    });

    it('names the time zone of the schedule one time', () => {
        const wrapper = mountWizard('schedule');

        expect(wrapper.text()).toContain('Times are in UTC.');
        expect(wrapper.text()).not.toContain('UTC-00:00');
    });

    it('asks for a confirmation before it schedules a send', async () => {
        const wrapper = mountWizard('schedule');

        await wrapper.find('#scheduled_for').setValue('2026-12-01T09:30');
        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Schedule send')!
            .trigger('click');

        const dialog = wrapper.find('[data-test="dialog"]');

        expect(dialog.text()).toContain('Schedule this newsletter?');
        expect(dialog.text()).toContain('42');
        expect(dialog.text()).toContain('from Ana <ana@example.com>');
        expect(dialog.text()).toContain('2026-12-01 09:30 UTC.');
    });
});

describe('Newsletter wizard for a new newsletter', () => {
    let formVisit: ReturnType<typeof vi.spyOn>;

    beforeEach(() => {
        visit.mockReset();
        formVisit = vi
            .spyOn(coreRouter, 'visit')
            .mockImplementation((() => undefined) as never);
        window.history.pushState({ page: 'create' }, '', '/newsletters/create');
    });

    afterEach(() => {
        formVisit.mockRestore();
        mounted?.unmount();
        mounted = null;
    });

    it('opens an empty content step with the default title', () => {
        const wrapper = mountWizard('content', null);

        expect(wrapper.get('h1').text()).toBe('Create newsletter');
        expect((wrapper.find('#title').element as HTMLInputElement).value).toBe(
            'Untitled newsletter',
        );
        expect(
            (wrapper.find('#subject').element as HTMLInputElement).value,
        ).toBe('');
    });

    it('lets the user leave an untouched new newsletter with no question', async () => {
        const wrapper = mountWizard('content', null);

        expect(linkVisit('/newsletters')).toBe(true);
        await wrapper.vm.$nextTick();
        expect(wrapper.find('[data-test="dialog"]').exists()).toBe(false);
    });

    it('creates the draft on the first save, then opens the next step', async () => {
        const wrapper = mountWizard('content', null);

        await wrapper.find('#subject').setValue('Hello');
        await wrapper.find('form').trigger('submit');

        expect(formVisit).toHaveBeenCalledTimes(1);
        const [url, options] = formVisit.mock.calls[0] as [
            string,
            {
                method: string;
                replace: boolean;
                data: { subject: string };
                onSuccess: (page: unknown) => void;
            },
        ];
        // The server opens the content step of the new draft in place of
        // the new page. Then the next step gets its own history entry.
        expect(url).toBe('/newsletters');
        expect(options.method).toBe('post');
        expect(options.replace).toBe(true);
        expect(options.data.subject).toBe('Hello');
        expect(visit).not.toHaveBeenCalled();

        options.onSuccess({ props: { draftNewsletter: { id: 9 } } });

        expect(visit).toHaveBeenCalledTimes(1);
        expect(visit).toHaveBeenCalledWith('/newsletters/9/variables');
        expect(linkVisit('/newsletters/9/variables')).toBe(true);
    });

    it('saves a saved draft to its own content step', async () => {
        const wrapper = mountWizard('content');

        await wrapper.find('form').trigger('submit');

        const [url, options] = formVisit.mock.calls[0] as [
            string,
            {
                method: string;
                replace: boolean;
                onSuccess?: (page: unknown) => void;
            },
        ];
        expect(url).toBe('/newsletters/5/content');
        expect(options.method).toBe('patch');
        expect(options.replace).toBe(false);

        options.onSuccess?.({ props: { draftNewsletter: savedDraft } });
        expect(visit).not.toHaveBeenCalled();
    });

    it('keeps the other steps closed until the first save', async () => {
        const wrapper = mountWizard('content', null);

        const audience = stepButton(wrapper, 'Audience');
        expect(audience.attributes('disabled')).toBeDefined();
        expect(wrapper.text()).toContain(
            'Save the content to create the draft and open the other steps.',
        );

        await audience.trigger('click');
        expect(wrapper.find('#subject').exists()).toBe(true);
    });
});
