import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';

/**
 * Stops a page visit when the page has unsaved changes, and asks the user
 * first. A link or a `router.visit()` to another page stops, and
 * `pendingUrl` gets its URL. The page shows a dialog: `leave()` continues
 * to the URL, and `stay()` closes the dialog. A reload or a close of the tab
 * shows the browser prompt.
 *
 * Saves, partial reloads and prefetches continue, because they do not
 * leave the page.
 */
export function useUnsavedChangesGuard(isDirty: () => boolean) {
    const pendingUrl = ref<string | null>(null);
    let leaving = false;
    let removeListener: (() => void) | null = null;

    const onBeforeUnload = (event: BeforeUnloadEvent): void => {
        if (!leaving && isDirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    };

    onMounted(() => {
        window.addEventListener('beforeunload', onBeforeUnload);

        removeListener = router.on('before', (event) => {
            const visit = event.detail.visit;

            if (
                leaving ||
                visit.method !== 'get' ||
                visit.prefetch ||
                visit.only.length > 0 ||
                !isDirty()
            ) {
                return;
            }

            pendingUrl.value = visit.url.href;

            return false;
        });
    });

    onBeforeUnmount(() => {
        window.removeEventListener('beforeunload', onBeforeUnload);
        removeListener?.();
    });

    const leave = (): void => {
        const url = pendingUrl.value;
        pendingUrl.value = null;

        if (url) {
            leaving = true;
            router.visit(url);
        }
    };

    const stay = (): void => {
        pendingUrl.value = null;
    };

    return { pendingUrl, leave, stay };
}
