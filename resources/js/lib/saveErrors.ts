import { nextTick } from 'vue';

import { toast } from '@/composables/useToast';

/**
 * After a failed save, scroll the first field error into view. The errors
 * show on the next render, so this waits one tick.
 */
export const scrollToFirstError = async (): Promise<void> => {
    await nextTick();

    const first = Array.from(
        document.querySelectorAll<HTMLElement>('[data-input-error]'),
    ).find((element) => element.textContent?.trim());

    const reduceMotion =
        window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ??
        false;

    first?.scrollIntoView({
        behavior: reduceMotion ? 'auto' : 'smooth',
        block: 'center',
    });
};

/**
 * Show the errors of a failed wizard save. A `status` error has no field
 * (the newsletter started to send), so it shows as a toast. The page then
 * scrolls to the first field error.
 */
export const showSaveErrors = (errors: Record<string, string>): void => {
    if (errors.status) {
        toast.error(errors.status);
    }

    void scrollToFirstError();
};
