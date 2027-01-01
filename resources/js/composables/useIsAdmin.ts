import { usePage } from '@inertiajs/vue3';
import { computed, type ComputedRef } from 'vue';

import type { AppPageProps } from '@/types';

/**
 * True when the signed-in user is an admin of the account. The admin-only
 * pages answer 403 to an Editor or a Viewer, so do not link them there.
 */
export function useIsAdmin(): ComputedRef<boolean> {
    const page = usePage<AppPageProps>();

    return computed(() => page.props.auth.user?.role === 'admin');
}
