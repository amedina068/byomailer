import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, ref } from 'vue';

type CloseOnBack = typeof import('../useCloseOnBack');

const CONTENT = '/newsletters/5/content';
const INERTIA_STATE = { page: { component: 'newsletters/Create' } };

const open = ref(false);
const close = vi.fn(() => {
    open.value = false;
});
/**
 * Stands in for the popstate listener of Inertia, which swaps the page.
 * It captures too, so it runs in the order that it was added, as all
 * `window` listeners do in Chromium.
 */
const inertiaPopstate = vi.fn();

let module: CloseOnBack;
let wrapper: VueWrapper | null = null;

const mountDialog = (): VueWrapper => {
    const Host = defineComponent({
        setup() {
            module.useCloseOnBack(open, close);

            return () => null;
        },
    });

    wrapper = mount(Host);

    return wrapper;
};

const back = async (): Promise<void> => {
    window.history.back();
    await flushPromises();
};

const forward = async (): Promise<void> => {
    window.history.forward();
    await flushPromises();
};

describe('useCloseOnBack', () => {
    beforeEach(async () => {
        vi.resetModules();
        module = await import('../useCloseOnBack');

        open.value = false;
        close.mockClear();
        inertiaPopstate.mockReset();

        window.history.pushState({ page: 'dashboard' }, '', '/dashboard');
        window.history.pushState(INERTIA_STATE, '', CONTENT);

        // app.ts adds the listener before Inertia starts.
        module.listenForBack();
        window.addEventListener('popstate', inertiaPopstate, {
            capture: true,
        });
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        window.removeEventListener('popstate', inertiaPopstate, {
            capture: true,
        });
    });

    it('adds one history entry with the same URL and the Inertia state when the dialog opens', async () => {
        mountDialog();
        const length = window.history.length;

        open.value = true;
        await flushPromises();

        expect(window.history.length).toBe(length + 1);
        expect(window.location.pathname).toBe(CONTENT);
        expect(window.history.state).toMatchObject(INERTIA_STATE);
        expect(window.history.state.bmCloseOnBack).toEqual(expect.any(String));
    });

    it('closes the dialog on Back and keeps the page', async () => {
        const pageBack = vi.fn(() => false);
        module.onPageBack(pageBack);
        mountDialog();
        open.value = true;
        await flushPromises();

        await back();

        expect(close).toHaveBeenCalledTimes(1);
        expect(open.value).toBe(false);
        expect(window.location.pathname).toBe(CONTENT);
        expect(window.history.state).toEqual(INERTIA_STATE);
        expect(inertiaPopstate).not.toHaveBeenCalled();
        expect(pageBack).not.toHaveBeenCalled();
    });

    it('removes its entry when the dialog closes in a different way', async () => {
        const pageBack = vi.fn(() => false);
        module.onPageBack(pageBack);
        mountDialog();
        open.value = true;
        await flushPromises();

        // Escape, Cancel and Apply all set the model to false.
        open.value = false;
        await flushPromises();

        expect(close).not.toHaveBeenCalled();
        expect(window.location.pathname).toBe(CONTENT);
        expect(window.history.state).toEqual(INERTIA_STATE);
        expect(inertiaPopstate).not.toHaveBeenCalled();
        expect(pageBack).not.toHaveBeenCalled();

        // The next Back leaves the page as usual.
        await back();

        expect(window.location.pathname).toBe('/dashboard');
        expect(inertiaPopstate).toHaveBeenCalledTimes(1);
    });

    it('keeps the dialog closed and the page when Forward follows Back', async () => {
        mountDialog();
        open.value = true;
        await flushPromises();
        await back();

        await forward();

        expect(open.value).toBe(false);
        expect(close).toHaveBeenCalledTimes(1);
        expect(window.location.pathname).toBe(CONTENT);
        expect(window.history.state).toEqual(INERTIA_STATE);
        expect(inertiaPopstate).not.toHaveBeenCalled();
    });

    it('does not close the dialog when only the hash changes', async () => {
        mountDialog();
        open.value = true;
        await flushPromises();

        window.dispatchEvent(new PopStateEvent('popstate', { state: null }));
        await flushPromises();

        expect(open.value).toBe(true);
        expect(close).not.toHaveBeenCalled();
    });

    it('does not go back when the dialog unmounts while it is open', async () => {
        mountDialog();
        open.value = true;
        await flushPromises();
        const goBack = vi.spyOn(window.history, 'back');

        wrapper!.unmount();
        wrapper = null;
        await flushPromises();

        expect(goBack).not.toHaveBeenCalled();
        goBack.mockRestore();

        // The entry is not a dialog any more, so Inertia gets the next Back.
        await back();

        expect(close).not.toHaveBeenCalled();
        expect(inertiaPopstate).toHaveBeenCalledTimes(1);
    });

    it('runs a page handler on Back when no dialog is open, and stops Inertia when it returns true', async () => {
        const pageBack = vi.fn(() => true);
        const remove = module.onPageBack(pageBack);

        await back();

        expect(pageBack).toHaveBeenCalledTimes(1);
        expect(inertiaPopstate).not.toHaveBeenCalled();

        remove();
        await back();

        expect(pageBack).toHaveBeenCalledTimes(1);
        expect(inertiaPopstate).toHaveBeenCalledTimes(1);
    });
});
