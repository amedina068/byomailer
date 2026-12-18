import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

import {
    formatDate,
    formatDateTime,
    formatRelative,
    type RelativeTimeOptions,
    resolveTimeZone,
} from '@/lib/dateFormat';

type DateValue = string | null | undefined;

/**
 * Formats dates in the time zone of the account (Settings > Profile).
 * If the account has no valid zone, it uses the zone of the browser.
 */
export function useDateFormat() {
    const page = usePage();
    const timeZone = computed(() => resolveTimeZone(page.props.auth?.timezone));

    return {
        timeZone,
        formatDate: (value: DateValue, emptyLabel?: string): string =>
            formatDate(value, timeZone.value, emptyLabel),
        formatDateTime: (
            value: DateValue,
            emptyLabel?: string,
            withSeconds?: boolean,
        ): string =>
            formatDateTime(value, timeZone.value, emptyLabel, withSeconds),
        formatRelative: (
            value: DateValue,
            options?: RelativeTimeOptions,
        ): string => formatRelative(value, timeZone.value, options),
    };
}
