import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick, ref } from 'vue';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));

vi.mock('@inertiajs/vue3', async (importOriginal) => {
    const inertia = await importOriginal<typeof import('@inertiajs/vue3')>();

    return {
        ...inertia,
        router: { visit, on: inertia.router.on.bind(inertia.router) },
    };
});

import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';

import { listenForBack } from '../useCloseOnBack';
import { useLeaveGuard } from '../useLeaveGuard';

// app.ts adds the Back listener before Inertia starts.
listenForBack();

const dirty = ref(false);
const dialogOpen = ref(false);

const Host = defineComponent({
    components: { UiDialog: Dialog, DialogContent, DialogTitle },
    setup() {
        return { guard: useLeaveGuard(() => dirty.value), dialogOpen };
    },
    template: `
        <div>
            <span data-test="asking">{{ guard.isAsking.value }}</span>
            <UiDialog :open="dialogOpen" @update:open="dialogOpen = $event">
                <DialogContent>
                    <DialogTitle>Who sees this section?</DialogTitle>
                </DialogContent>
            </UiDialog>
        </div>
    `,
});

/** Fires the Inertia `before` event of a visit, as the router does. */
const inertiaVisit = (
    path: string,
    options: Record<string, unknown> = {},
): boolean =>
    document.dispatchEvent(
        new CustomEvent('inertia:before', {
            cancelable: true,
            detail: {
                visit: {
                    url: new URL(path, window.location.origin),
                    method: 'get',
                    prefetch: false,
                    ...options,
                },
            },
        }),
    );

/**
 * Stands in for the popstate listener of Inertia, which swaps the page.
 * Inertia adds it when the app starts, before a page mounts. It captures
 * too, so it runs in the order that it was added, as all `window`
 * listeners do in Chromium.
 */
const inertiaPopstate = vi.fn();
let wrapper: ReturnType<typeof mount> | null = null;

const asking = (): string => wrapper!.find('[data-test="asking"]').text();

describe('useLeaveGuard', () => {
    beforeEach(() => {
        visit.mockReset();
        inertiaPopstate.mockReset();
        dirty.value = false;
        dialogOpen.value = false;
        window.history.pushState({ page: 'dashboard' }, '', '/dashboard');
        window.history.pushState(
            { page: 'content' },
            '',
            '/newsletters/5/content',
        );
        window.addEventListener('popstate', inertiaPopstate, {
            capture: true,
        });
        wrapper = mount(Host, { attachTo: document.body });
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        window.removeEventListener('popstate', inertiaPopstate, {
            capture: true,
        });
    });

    it('closes an open dialog on Back and keeps the page', async () => {
        dirty.value = true;
        dialogOpen.value = true;
        await flushPromises();
        expect(document.body.textContent).toContain('Who sees this section?');

        window.history.back();
        await flushPromises();

        expect(dialogOpen.value).toBe(false);
        expect(inertiaPopstate).not.toHaveBeenCalled();
        expect(window.location.pathname).toBe('/newsletters/5/content');
        expect(asking()).toBe('false');
    });

    it('closes an open dialog on Back when nothing is unsaved', async () => {
        dialogOpen.value = true;
        await flushPromises();

        window.history.back();
        await flushPromises();

        expect(dialogOpen.value).toBe(false);
        expect(inertiaPopstate).not.toHaveBeenCalled();
        expect(window.location.pathname).toBe('/newsletters/5/content');
    });

    it('asks the browser to confirm a reload or a closed tab with unsaved changes', () => {
        const clean = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(clean);
        expect(clean.defaultPrevented).toBe(false);

        dirty.value = true;
        const unsaved = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(unsaved);
        expect(unsaved.defaultPrevented).toBe(true);
    });

    it('lets saves, prefetches and reloads of the same page through', async () => {
        dirty.value = true;

        expect(inertiaVisit('/tags', { prefetch: true })).toBe(true);
        expect(inertiaVisit('/newsletters/5/content')).toBe(true);
        expect(inertiaVisit('/newsletters/5', { method: 'patch' })).toBe(true);
        await nextTick();
        expect(asking()).toBe('false');

        expect(inertiaVisit('/tags')).toBe(false);
        await nextTick();
        expect(asking()).toBe('true');
    });

    it('stops all checks when the page unmounts', () => {
        dirty.value = true;
        wrapper!.unmount();
        wrapper = null;

        expect(inertiaVisit('/tags')).toBe(true);

        window.history.back();
        expect(inertiaPopstate).toHaveBeenCalledTimes(1);
    });
});
