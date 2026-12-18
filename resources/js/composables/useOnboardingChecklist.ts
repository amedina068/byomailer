import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

import type { AppPageProps } from '@/types';

/**
 * The setup guide checklist of the client. The guide shows until each task
 * is done. The app layout uses `isVisible` to keep space for the guide.
 */
export function useOnboardingChecklist() {
    const page = usePage<AppPageProps>();
    const checklist = computed(() => page.props.onboardingChecklist);
    const isVisible = computed(
        () =>
            !!checklist.value &&
            checklist.value.completed < checklist.value.total,
    );

    return { checklist, isVisible };
}
