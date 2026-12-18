import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

import type { AppPageProps } from '@/types';

/** The server sends the same text when a Viewer tries to save. */
export const VIEW_ONLY_MESSAGE =
    'You have view-only access. Ask an admin to change your role to edit.';

/**
 * A Viewer can open every page but cannot save. Edit pages disable their
 * save controls and editors when `isReadOnly` is true.
 */
export function useAccessLevel() {
    const page = usePage<AppPageProps>();
    const isReadOnly = computed(() => page.props.auth?.user?.role === 'viewer');

    return { isReadOnly };
}
