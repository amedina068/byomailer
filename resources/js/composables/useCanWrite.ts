import { usePage } from '@inertiajs/vue3';
import { computed, type ComputedRef } from 'vue';

import type { AppPageProps } from '@/types';

/**
 * False for a Viewer. The server answers 403 to each write of a Viewer, so do
 * not show them a button that makes a record.
 */
export function useCanWrite(): ComputedRef<boolean> {
    const page = usePage<AppPageProps>();

    return computed(() => page.props.auth.user?.role !== 'viewer');
}
