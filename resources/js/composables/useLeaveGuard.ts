import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

import { onPageBack } from '@/composables/useCloseOnBack';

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
 * When a dialog is open, Back closes the dialog and the page stays. A dialog
 * with `useCloseOnBack` has its own history entry, so this also works when the
 * previous entry is a different document. This guard closes the other dialogs.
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

    /** Returns true when it keeps the page. Then Inertia does not swap it. */
    const onPopstate = (event: PopStateEvent): boolean => {
        if (allowNextPopstate) {
            allowNextPopstate = false;

            return false;
        }

        // A change of the hash only does not leave the page.
        if (event.state === null) {
            return false;
        }

        const dialogOpen = document.querySelector(OPEN_DIALOG) !== null;

        if (!dialogOpen && !isDirty()) {
            return false;
        }

        window.history.pushState(entry.state, '', entry.url);

        if (dialogOpen) {
            window.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Escape' }),
            );

            return true;
        }

        pendingLeave.value = () => {
            allowNextPopstate = true;
            window.history.back();
        };

        return true;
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
    let removePopstate = (): void => {};

    onMounted(() => {
        rememberEntry();
        removeBefore = router.on('before', onBefore);
        removeNavigate = router.on('navigate', rememberEntry);
        // The listener runs before Inertia swaps the page.
        removePopstate = onPageBack(onPopstate);
        window.addEventListener('beforeunload', onBeforeUnload);
    });

    onBeforeUnmount(() => {
        removeBefore();
        removeNavigate();
        removePopstate();
        window.removeEventListener('beforeunload', onBeforeUnload);
    });

    return { isAsking, visit, leave, stay };
}
