import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

import {
    CONNECTOR_OPTIONS,
    MODE_OPTIONS,
} from '@/components/newsletters/filters/filterDefaults';
import type { ConditionOptions, ConditionValue } from '@/lib/conditionFilters';

const OPTIONS: ConditionOptions = {
    tags: [{ name: 'vip' }],
    lists: [{ id: 1, name: 'Customers' }],
    topics: [{ id: 2, name: 'Offers', list_name: 'Customers' }],
    attribute_keys: ['plan'],
    segments: [
        { id: 3, name: 'Old buyers', archived: true },
        { id: 4, name: 'New buyers', archived: false },
    ],
    truncated: {
        tags: false,
        lists: false,
        topics: false,
        attribute_keys: false,
        segments: false,
    },
};

const NO_OPTIONS: ConditionOptions = {
    ...OPTIONS,
    tags: [],
    lists: [],
    topics: [],
    attribute_keys: [],
    segments: [],
};

const { get } = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('axios', () => ({ default: { get } }));

vi.mock('@/routes', () => ({
    conditionOptions: () => ({ url: '/condition-options' }),
}));

/*
 * Load the dialog one time when the file loads. The first transform of the
 * dialog and its imports is slow, and the test timeout does not include
 * this step. Each test then imports a fresh copy from the transform cache.
 */
await import('../ConditionDialog.vue');

let wrapper: VueWrapper | null = null;

/** The options composable caches in module scope, so each test gets a fresh copy. */
const render = async (props: Record<string, unknown> = {}) => {
    vi.resetModules();
    const ConditionDialog = (await import('../ConditionDialog.vue')).default;

    wrapper = mount(ConditionDialog, {
        props: { open: true, ...props },
        attachTo: document.body,
    });
    await flushPromises();

    return wrapper;
};

const body = () => document.body;
const select = (id: string) =>
    body().querySelector<HTMLSelectElement>(`#${id}`)!;
const button = (text: string) =>
    [...body().querySelectorAll('button')].find(
        (element) => element.textContent?.trim() === text,
    )!;

const choose = async (id: string, value: string) => {
    const element = select(id);
    element.value = value;
    element.dispatchEvent(new Event('change'));
    await flushPromises();
};

describe('ConditionDialog', () => {
    beforeEach(() => {
        get.mockReset();
        get.mockResolvedValue({ data: OPTIONS });
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        document.body.innerHTML = '';
    });

    it('disables Apply and shows the reason until every filter has a value', async () => {
        await render();

        expect(body().textContent).toContain('Who sees this section?');
        expect(button('Apply').disabled).toBe(true);
        expect(body().textContent).toContain('Pick at least one tag.');
        expect(button('Apply').getAttribute('aria-describedby')).toBe(
            'condition-dialog-reason',
        );

        await choose('tag-select-0-0', 'vip');

        expect(button('Apply').disabled).toBe(false);
        expect(body().textContent).not.toContain('Pick at least one tag.');
    });

    it('emits the filter list in the stored format and closes', async () => {
        await render();
        await choose('tag-select-0-0', 'vip');

        button('Apply').click();
        await nextTick();

        expect(wrapper!.emitted('apply')).toEqual([
            [
                [
                    {
                        connector: 'and',
                        category: 'tags',
                        mode: 'any',
                        values: ['vip'],
                    },
                ],
            ],
        ]);
        expect(wrapper!.emitted('update:open')).toEqual([[false]]);
    });

    it('emits one segment and does not let an archived segment be picked', async () => {
        await render();
        body()
            .querySelector<HTMLInputElement>('input[value="segment"]')!
            .click();
        await flushPromises();

        const archived = [...select('condition-segment').options].find(
            (option) => option.value === '3',
        )!;
        expect(archived.textContent).toContain('Old buyers (archived)');
        expect(archived.disabled).toBe(true);
        expect(body().textContent).toContain('Pick a segment.');

        await choose('condition-segment', '4');
        button('Apply').click();
        await nextTick();

        expect(wrapper!.emitted('apply')).toEqual([[{ segment_id: 4 }]]);
    });

    it('opens with the condition of the section that asked for the edit', async () => {
        const initial: ConditionValue = [
            { connector: 'and', category: 'lists', mode: 'none', values: [1] },
        ];
        await render({ initial });

        expect(select('condition-category-0').value).toBe('lists');
        expect(select('condition-mode-0').value).toBe('none');
        expect(select('list-select-0-0').value).toBe('1');
        expect(button('Apply').disabled).toBe(false);
    });

    it('shows one empty-state line with a link for each category that has nothing', async () => {
        get.mockResolvedValue({ data: NO_OPTIONS });
        await render();

        const text = body().textContent ?? '';
        expect(text).toContain('You have no tags yet.');
        expect(text).toContain('You have no lists yet.');
        expect(text).toContain('You have no topics yet.');
        expect(text).toContain('You have no contact attributes yet.');
        expect(text).toContain('You have no segments yet.');

        const links = [...body().querySelectorAll('a')].map((link) =>
            link.getAttribute('href'),
        );
        expect(links).toEqual(
            expect.arrayContaining([
                '/tags',
                '/lists',
                '/attributes',
                '/segments',
            ]),
        );
        expect(button('Add filter').disabled).toBe(true);
        expect(body().textContent).toContain(
            'Create a tag, list or segment first. See the links below.',
        );
        expect(body().textContent).not.toContain('Add at least one filter.');

        const segmentRadio = body().querySelector<HTMLInputElement>(
            'input[value="segment"]',
        )!;
        expect(segmentRadio.disabled).toBe(true);
        expect(segmentRadio.closest('label')!.textContent).toContain(
            'Contacts in a segment (none yet)',
        );
    });

    it('shows the segment line when every segment is archived', async () => {
        get.mockResolvedValue({
            data: {
                ...OPTIONS,
                segments: [{ id: 3, name: 'Old buyers', archived: true }],
            },
        });
        await render();

        expect(
            body().querySelector<HTMLInputElement>('input[value="segment"]')!
                .disabled,
        ).toBe(true);
        expect(body().textContent).toContain('All your segments are archived.');
    });

    it('shows the category lines only while the author picks filters', async () => {
        get.mockResolvedValue({ data: { ...OPTIONS, tags: [] } });
        await render();
        expect(body().textContent).toContain('You have no tags yet.');

        body()
            .querySelector<HTMLInputElement>('input[value="segment"]')!
            .click();
        await flushPromises();

        expect(body().textContent).not.toContain('You have no tags yet.');
    });

    it('names each filter row and uses the labels of the audience step', async () => {
        await render();
        button('Add filter').click();
        await flushPromises();

        const legends = [...body().querySelectorAll('fieldset legend')].map(
            (legend) => legend.textContent?.trim(),
        );
        expect(legends).toEqual(
            expect.arrayContaining(['Filter 1', 'Filter 2']),
        );
        expect(
            [...select('condition-mode-0').options].map((o) =>
                o.textContent?.trim(),
            ),
        ).toEqual(MODE_OPTIONS.map((option) => option.label));
        expect(
            [...select('condition-connector-1').options].map((o) =>
                o.textContent?.trim(),
            ),
        ).toEqual(CONNECTOR_OPTIONS.map((option) => option.label));
    });

    it('moves the focus to the next row or to Add filter after a remove', async () => {
        await render();
        button('Add filter').click();
        await flushPromises();

        body()
            .querySelector<HTMLButtonElement>('[aria-label="Remove filter 1"]')!
            .click();
        await flushPromises();
        expect(document.activeElement?.id).toBe('condition-category-0');

        body()
            .querySelector<HTMLButtonElement>('[aria-label="Remove filter 1"]')!
            .click();
        await flushPromises();
        expect(document.activeElement).toBe(button('Add filter'));
    });

    /*
     * QA-mobile-6: at 360 x 440 Apply was below the fold. QA S-11b: a sticky
     * footer floated in the middle of the dialog, with filters below it.
     */
    it('keeps Apply and Cancel in a footer at the bottom of the dialog box, and only the body scrolls', async () => {
        await render();

        const content = body().querySelector<HTMLElement>(
            '[data-slot="dialog-content"]',
        )!;
        const header = content.querySelector<HTMLElement>(
            '[data-slot="dialog-header"]',
        )!;
        const scroller = content.querySelector<HTMLElement>(
            '[data-slot="condition-dialog-body"]',
        )!;
        const footer = content.querySelector<HTMLElement>(
            '[data-slot="dialog-footer"]',
        )!;
        const classes = (element: HTMLElement): string[] => [
            ...element.classList,
        ];

        // A flex column: header, body, footer, in this order.
        expect(classes(content)).toEqual(
            expect.arrayContaining([
                'flex',
                'flex-col',
                'max-h-[90dvh]',
                'overflow-hidden',
                'p-0',
            ]),
        );
        expect(classes(content)).not.toContain('grid');
        expect(classes(content)).not.toContain('overflow-y-auto');
        const sections = [...content.children].filter(
            (element) => element.getAttribute('data-slot') !== 'dialog-close',
        );
        expect(sections).toEqual([header, scroller, footer]);

        // Only the body scrolls. The header and the footer keep their size.
        expect(classes(scroller)).toEqual(
            expect.arrayContaining(['min-h-0', 'flex-1', 'overflow-y-auto']),
        );
        expect(classes(header)).toContain('shrink-0');
        expect(classes(footer)).toContain('shrink-0');
        expect(classes(footer)).not.toContain('sticky');
        expect(footer.className).not.toMatch(/(^|\s)-m[xb]-/);
        // Cancel and Apply share one row on a phone too, so the body keeps its space.
        expect(classes(footer)).toEqual(
            expect.arrayContaining(['flex-row', 'flex-wrap', 'justify-end']),
        );
        expect(classes(footer)).not.toContain('flex-col-reverse');
        expect(scroller.querySelector('#condition-add-filter')).not.toBeNull();

        expect(footer.contains(button('Apply'))).toBe(true);
        expect(footer.contains(button('Cancel'))).toBe(true);
        expect(classes(footer)).toContain('bg-background');
    });

    // QA-a11y-7a: a plain "Remove" read like a remove of the whole condition.
    it('names the value that each value Remove button removes', async () => {
        await render({
            initial: [
                {
                    connector: 'and',
                    category: 'tags',
                    mode: 'any',
                    values: ['vip'],
                },
            ],
        });

        const names = [...body().querySelectorAll('button')]
            .filter((element) => element.textContent?.trim() === 'Remove')
            .map((element) => element.getAttribute('aria-label'));

        expect(names).toEqual(['Remove tag vip']);
    });

    it('announces the loading text', async () => {
        get.mockReturnValue(new Promise(() => {}));
        await render();

        expect(body().querySelector('[role="status"]')!.textContent).toContain(
            'Loading the options…',
        );
    });

    it('emits a close on Escape', async () => {
        await render();

        document.activeElement!.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        );
        await nextTick();

        expect(wrapper!.emitted('update:open')).toEqual([[false]]);
        expect(wrapper!.emitted('apply')).toBeUndefined();
    });

    it('keeps the focus inside the dialog and returns it to the opener', async () => {
        const opener = document.createElement('button');
        document.body.appendChild(opener);
        opener.focus();

        await render();
        expect(
            body()
                .querySelector('[role="dialog"]')!
                .contains(document.activeElement),
        ).toBe(true);

        await wrapper!.setProps({ open: false });
        await flushPromises();

        expect(document.activeElement).toBe(opener);
    });

    it('asks the server again on each open, so a new tag shows', async () => {
        await render();
        get.mockResolvedValue({
            data: {
                ...OPTIONS,
                tags: [{ name: 'vip' }, { name: 'made-later' }],
            },
        });

        await wrapper!.setProps({ open: false });
        await wrapper!.setProps({ open: true });
        await flushPromises();

        expect(get).toHaveBeenCalledTimes(2);
        const names = [...select('tag-select-0-0').options].map(
            (option) => option.value,
        );
        expect(names).toContain('made-later');
    });

    it('shows the load error as text with a way to try again', async () => {
        get.mockRejectedValue(new Error('Network Error'));
        await render();

        expect(body().textContent).toContain(
            'The condition options did not load. Try again.',
        );
        expect(button('Apply').disabled).toBe(true);

        get.mockResolvedValue({ data: OPTIONS });
        button('Try again').click();
        await flushPromises();

        expect(select('tag-select-0-0')).not.toBeNull();
    });
});
