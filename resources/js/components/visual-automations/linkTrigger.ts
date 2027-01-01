/**
 * A copy of the server rule of the link trigger in
 * `App\Support\VisualAutomationLinkTriggerRules`. The trigger keeps the link
 * name in `link_name`, because `value` holds a record id for the other kinds.
 */
import { usePage } from '@inertiajs/vue3';
import { computed, type ComputedRef } from 'vue';

import { LINK_NAME_MAX_LENGTH, normalizeLinkName } from '@/lib/linkClicks';

export const LINK_NAME_MESSAGE = 'Enter a link name with a letter or a digit.';

/** The errors of the link name of a trigger, keyed by the data field. */
export function linkTriggerErrors(
    data: Record<string, unknown>,
): Record<string, string> {
    if (data.trigger_type !== 'link_clicked') {
        return {};
    }

    const name = typeof data.link_name === 'string' ? data.link_name : '';

    return name.length <= LINK_NAME_MAX_LENGTH && normalizeLinkName(name)
        ? {}
        : { link_name: LINK_NAME_MESSAGE };
}

/**
 * The link names that the emails of the account use. The page props carry
 * them, so the builder page does not pass them on.
 */
export function useLinkNames(): ComputedRef<string[]> {
    const page = usePage();

    return computed(
        () => (page.props as { linkNames?: string[] }).linkNames ?? [],
    );
}
