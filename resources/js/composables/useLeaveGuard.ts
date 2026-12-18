import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const OPEN_DIALOG =
    '[role="dialog"][data-state="open"], [role="alertdialog"][data-state="open"]';

const withoutHash = (href: string): string => href.split('#')[0];

/**
 * Asks "Leave without saving?" before the user leaves a page with unsaved
 * changes. The guard covers every way out of the page:
 *
 * - an Inertia visit to another URL (sidebar, links, step bar),
 * - the browser Back and Forward buttons,
 * - a reload or a closed tab (the browser shows its own prompt).
 *
 * When a dialog is open, Back closes the dialog and the page stays.
 */
export function useLeaveGuard(isDirty: () => boolean) {
    const pendingLeave = ref<(() => void) | null>(null);
    const isAsking = computed(() => pendingLeave.value !== null);

    let allowNextVisit = false;
    let allowNextPopstate = false;
    let entry: { state: unknown; url: string } = { state: null, url: '' };

    const rememberEntry = (): void => {
        entry = { state: window.history.state, url: window.location.href };
    };

    /** Runs a visit that the guard lets through. */
    const allowVisit = (go: () => void): void => {
        allowNextVisit = true;

        try {
            go();
        } finally {
            allowNextVisit = false;
        }
    };

    /** Opens `url` at once, or asks first when the page has unsaved changes. */
    const visit = (url: string): void => {
        if (isDirty()) {
            pendingLeave.value = () => allowVisit(() => router.visit(url));

            return;
        }

        router.visit(url);
    };

    const leave = (): void => {
        const action = pendingLeave.value;
        pendingLeave.value = null;
        action?.();
    };

    const stay = (): void => {
        pendingLeave.value = null;
    };

    const onBefore = (event: CustomEvent): boolean | void => {
        const pending = event.detail.visit;

        if (allowNextVisit || pending.method !== 'get' || pending.prefetch) {
            return;
        }

        const target =
            pending.url instanceof URL ? pending.url.href : String(pending.url);

        // A reload of this page keeps the user on the page.
        if (
            withoutHash(target) === withoutHash(window.location.href) ||
            !isDirty()
        ) {
            return;
        }

        pendingLeave.value = () =>
            allowVisit(() =>
                router.visit(target, {
                    replace: pending.replace,
                    preserveScroll: pending.preserveScroll === true,
                }),
            );

        return false;
    };

    const onPopstate = (event: PopStateEvent): void => {
        if (allowNextPopstate) {
            allowNextPopstate = false;

            return;
        }

        // A change of the hash only does not leave the page.
        if (event.state === null) {
            return;
        }

        const dialogOpen = document.querySelector(OPEN_DIALOG) !== null;

        if (!dialogOpen && !isDirty()) {
            return;
        }

        // Inertia listens to popstate on window too. A capture listener runs
        // first, so this stops Inertia before it swaps the page.
        event.stopImmediatePropagation();
        window.history.pushState(entry.state, '', entry.url);

        if (dialogOpen) {
            window.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Escape' }),
            );

            return;
        }

        pendingLeave.value = () => {
            allowNextPopstate = true;
            window.history.back();
        };
    };

    const onBeforeUnload = (event: BeforeUnloadEvent): void => {
        if (!isDirty()) {
            return;
        }

        event.preventDefault();
        event.returnValue = '';
    };

    let removeBefore = (): void => {};
    let removeNavigate = (): void => {};

    onMounted(() => {
        rememberEntry();
        removeBefore = router.on('before', onBefore);
        removeNavigate = router.on('navigate', rememberEntry);
        window.addEventListener('popstate', onPopstate, { capture: true });
        window.addEventListener('beforeunload', onBeforeUnload);
    });

    onBeforeUnmount(() => {
        removeBefore();
        removeNavigate();
        window.removeEventListener('popstate', onPopstate, { capture: true });
        window.removeEventListener('beforeunload', onBeforeUnload);
    });

    return { isAsking, visit, leave, stay };
}
