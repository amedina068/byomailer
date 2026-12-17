import axios from 'axios';
import { readonly, ref, type Ref } from 'vue';

import type { ConditionOptions } from '@/lib/conditionFilters';
import { conditionOptions as conditionOptionsRoute } from '@/routes';

interface UseConditionOptions {
    /** The picker choices of the client, or null until a load succeeds. */
    options: Readonly<Ref<ConditionOptions | null>>;
    /** True while the request is in flight. */
    loading: Readonly<Ref<boolean>>;
    /** The text to show when the last request failed, else null. */
    error: Readonly<Ref<string | null>>;
    /** Request the options if this page has none yet. */
    load: () => Promise<void>;
}

/*
 * One module cache for every section header and dialog. The first load()
 * sends the request, and later calls share it. A failed request leaves the
 * cache empty, so the next load() tries again.
 */
const options = ref<ConditionOptions | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);
let pending: Promise<void> | null = null;

const request = async (): Promise<void> => {
    loading.value = true;
    error.value = null;

    try {
        const { data } = await axios.get<ConditionOptions>(
            conditionOptionsRoute().url,
        );

        options.value = data;
    } catch {
        error.value = 'The condition options did not load. Try again.';
    } finally {
        loading.value = false;
        pending = null;
    }
};

const load = (): Promise<void> => {
    if (options.value) {
        return Promise.resolve();
    }

    pending ??= request();

    return pending;
};

export function useConditionOptions(): UseConditionOptions {
    return {
        options: readonly(options) as Readonly<Ref<ConditionOptions | null>>,
        loading: readonly(loading),
        error: readonly(error),
        load,
    };
}
