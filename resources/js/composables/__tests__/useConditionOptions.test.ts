import { beforeEach, describe, expect, it, vi } from 'vitest';

import type { ConditionOptions } from '@/lib/conditionFilters';

const OPTIONS: ConditionOptions = {
    tags: [{ name: 'vip' }],
    lists: [{ id: 1, name: 'Customers' }],
    topics: [{ id: 2, name: 'Offers', list_name: 'Customers' }],
    attribute_keys: ['plan'],
    segments: [{ id: 3, name: 'Old buyers', archived: true }],
    truncated: {
        tags: false,
        lists: false,
        topics: false,
        attribute_keys: false,
        segments: false,
    },
};

const { get } = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('axios', () => ({ default: { get } }));

vi.mock('@/routes', () => ({
    conditionOptions: () => ({ url: '/condition-options' }),
}));

/*
 * Load the composable one time when the file loads. The first transform is
 * slow, and the test timeout does not include this step. Each test then
 * imports a fresh copy from the transform cache.
 */
await import('../useConditionOptions');

/** The composable caches in module scope, so each test imports a fresh copy. */
const freshComposable = async () => {
    vi.resetModules();

    return (await import('../useConditionOptions')).useConditionOptions;
};

describe('useConditionOptions', () => {
    beforeEach(() => {
        get.mockReset();
        get.mockResolvedValue({ data: OPTIONS });
    });

    it('makes no request before the first load', async () => {
        const useConditionOptions = await freshComposable();

        const { options, loading } = useConditionOptions();

        expect(get).not.toHaveBeenCalled();
        expect(options.value).toBeNull();
        expect(loading.value).toBe(false);
    });

    it('makes one request for many callers and shares the result', async () => {
        const useConditionOptions = await freshComposable();
        const header = useConditionOptions();
        const dialog = useConditionOptions();

        const pending = Promise.all([header.load(), dialog.load()]);
        expect(header.loading.value).toBe(true);
        await pending;
        await dialog.load();

        expect(get).toHaveBeenCalledTimes(1);
        expect(get).toHaveBeenCalledWith('/condition-options');
        expect(header.options.value).toEqual(OPTIONS);
        expect(dialog.options.value).toEqual(OPTIONS);
        expect(header.loading.value).toBe(false);
    });

    it('refresh() asks the server again even when the options are cached', async () => {
        const useConditionOptions = await freshComposable();
        const { options, load, refresh } = useConditionOptions();
        await load();
        const withNewTag = {
            ...OPTIONS,
            tags: [{ name: 'vip' }, { name: 'new' }],
        };
        get.mockResolvedValueOnce({ data: withNewTag });

        const pending = Promise.all([refresh(), refresh(), load()]);
        expect(options.value).toEqual(OPTIONS);
        await pending;

        expect(get).toHaveBeenCalledTimes(2);
        expect(options.value).toEqual(withNewTag);
    });

    it('keeps the cached options when a refresh fails', async () => {
        const useConditionOptions = await freshComposable();
        const { options, error, load, refresh } = useConditionOptions();
        await load();
        get.mockRejectedValueOnce(new Error('Network Error'));

        await refresh();

        expect(options.value).toEqual(OPTIONS);
        expect(error.value).toBe(
            'The condition options did not load. Try again.',
        );
    });

    it('sets the error state on a failed request and tries again on the next load', async () => {
        const useConditionOptions = await freshComposable();
        const { options, error, loading, load } = useConditionOptions();
        get.mockRejectedValueOnce(new Error('Network Error'));

        await load();

        expect(error.value).toBe(
            'The condition options did not load. Try again.',
        );
        expect(options.value).toBeNull();
        expect(loading.value).toBe(false);

        await load();

        expect(get).toHaveBeenCalledTimes(2);
        expect(error.value).toBeNull();
        expect(options.value).toEqual(OPTIONS);
    });
});
