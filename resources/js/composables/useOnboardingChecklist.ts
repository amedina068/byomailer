import { router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

import { hide, show } from '@/routes/setup-guide';
import type { AppPageProps } from '@/types';

/**
 * The setup guide checklist of the client. The guide shows until each task
 * is done or until the user hides it. The app layout uses `isVisible` to keep
 * space for the guide. The user menu uses `canShowAgain` to open a hidden
 * guide again.
 */
export function useOnboardingChecklist() {
    const page = usePage<AppPageProps>();
    const checklist = computed(() => page.props.onboardingChecklist);
    const hasOpenTasks = computed(
        () =>
            !!checklist.value &&
            checklist.value.completed < checklist.value.total,
    );
    const isVisible = computed(
        () => hasOpenTasks.value && !checklist.value?.hidden,
    );
    const canShowAgain = computed(
        () => hasOpenTasks.value && !!checklist.value?.hidden,
    );

    function hideGuide(options: { onFinish?: () => void } = {}): void {
        router.post(hide.url(), {}, { preserveScroll: true, ...options });
    }

    function showGuide(): void {
        router.post(show.url(), {}, { preserveScroll: true });
    }

    return { checklist, isVisible, canShowAgain, hideGuide, showGuide };
}
