import type { Editor } from '@tiptap/core';
import { EditorContent, useEditor } from '@tiptap/vue-3';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';

import type { ConditionOptions } from '@/lib/conditionFilters';

import { ConditionalSection } from '../ConditionalSection';
import { EMAIL_CONTENT_EXTENSIONS } from '../emailExtensions';

const OPTIONS: ConditionOptions = {
    tags: [{ name: 'vip' }],
    lists: [{ id: 1, name: 'Customers' }],
    topics: [],
    attribute_keys: ['plan'],
    segments: [
        { id: 3, name: 'Buyers', archived: false },
        { id: 4, name: 'Old buyers', archived: true },
    ],
    truncated: {
        tags: false,
        lists: false,
        topics: false,
        attribute_keys: false,
        segments: false,
    },
};

const { load } = vi.hoisted(() => ({ load: vi.fn() }));
const options = ref<ConditionOptions | null>(null);

vi.mock('@/composables/useConditionOptions', () => ({
    useConditionOptions: () => ({
        options,
        loading: ref(false),
        error: ref(null),
        load,
    }),
}));

const attr = (value: unknown): string =>
    (typeof value === 'string' ? value : JSON.stringify(value)).replaceAll(
        '"',
        '&quot;',
    );

const tags = (mode: string, values: unknown[]) => [
    { connector: 'and', category: 'tags', mode, values },
];

const header = (group: HTMLElement): HTMLElement =>
    group.querySelector('[contenteditable="false"]') as HTMLElement;

let wrapper: VueWrapper;
let editor: Editor;

const mountEditor = async (
    condition: unknown,
): Promise<{ group: HTMLElement; text: string }> => {
    const content = `<div data-bm-condition="${attr(condition)}"><p>VIP text</p></div>`;
    const Harness = defineComponent(() => {
        const instance = useEditor({
            extensions: [...EMAIL_CONTENT_EXTENSIONS, ConditionalSection],
            content,
        });

        return () => {
            if (!instance.value) {
                return null;
            }

            editor = instance.value;

            return h(EditorContent, { editor: instance.value });
        };
    });

    wrapper = mount(Harness, { attachTo: document.body });
    await flushPromises();

    const group = document.querySelector('[role="group"]') as HTMLElement;

    return { group, text: header(group).textContent ?? '' };
};

const button = (group: HTMLElement, name: string): HTMLButtonElement =>
    [...group.querySelectorAll('button')].find(
        (item) => item.textContent?.trim() === name,
    ) as HTMLButtonElement;

describe('ConditionalSectionView', () => {
    beforeEach(() => {
        options.value = OPTIONS;
        load.mockReset();
        load.mockResolvedValue(undefined);
    });

    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
    });

    it('shows who sees the section in a named, non-editable header', async () => {
        const { group, text } = await mountEditor(tags('any', ['vip']));

        expect(group.getAttribute('aria-label')).toBe(
            'Conditional section: shown only if has tag vip',
        );
        expect(text).toContain('Shown only if: has tag vip');
        expect(group.textContent).toContain('VIP text');
        expect(group.textContent).not.toContain('Nobody sees');
        expect(load).toHaveBeenCalledOnce();
        expect(editor.getHTML()).toBe(
            `<div data-bm-condition="${attr(tags('any', ['vip']))}"><p>VIP text</p></div>`,
        );
    });

    it('has real buttons in the tab order, and Edit calls the hook', async () => {
        const { group } = await mountEditor(tags('any', ['vip']));

        const names = {
            'Edit who sees this': 'Edit who sees this: has tag vip',
            'Remove (show to everyone)':
                'Remove (show to everyone): has tag vip',
        };

        for (const [text, name] of Object.entries(names)) {
            const item = button(group, text);

            expect(item.getAttribute('aria-label')).toBe(name);
            expect(item.type).toBe('button');
            expect(item.tabIndex).toBe(0);
            expect(item.className).toContain('focus-visible:ring-2');
        }

        const onEditRequest = vi.fn();
        editor.storage.conditionalSection.onEditRequest = onEditRequest;

        button(group, 'Edit who sees this').click();

        expect(onEditRequest).toHaveBeenCalledWith(0);
    });

    // QA-mobile-4: a nested section at 360 px squeezed the buttons to 5 lines.
    it('stacks the sentence above the buttons when the section is narrow', async () => {
        const { group } = await mountEditor(tags('any', ['vip']));
        const head = header(group);
        const row = head.firstElementChild as HTMLElement;
        const actions = button(group, 'Edit who sees this')
            .parentElement as HTMLElement;

        // The section width, not the screen width, sets the layout.
        expect(head.className).toContain('@container');
        expect(row.className).toContain('flex-col');
        expect(row.className).toContain('@lg:flex-row');
        expect(actions.className).toContain('flex-wrap');
        expect(actions.className).toContain('gap-2');
        expect(row.lastElementChild).toBe(actions);
    });

    // QA-a11y-4: axe target-size found 20 px targets that were 4 px apart.
    it('gives each header button a target of 24 px, and 44 px on touch', async () => {
        const { group } = await mountEditor(tags('any', ['vip']));

        for (const name of [
            'Edit who sees this',
            'Remove (show to everyone)',
        ]) {
            const classes = button(group, name).className;

            expect(classes).toContain('min-h-6');
            expect(classes).toContain('pointer-coarse:min-h-11');
        }
    });

    // QA S-11b: in a nested section at 360 px, Remove ran past the inner box edge.
    it('keeps each header button inside the section padding', async () => {
        const { group } = await mountEditor(tags('any', ['vip']));

        for (const name of [
            'Edit who sees this',
            'Remove (show to everyone)',
        ]) {
            const classes = button(group, name).classList;

            expect(classes).toContain('max-w-full');
            expect(classes).toContain('text-left');
            expect(classes).not.toContain('whitespace-nowrap');
        }
    });

    it('removes the condition, keeps the text, and undo restores it', async () => {
        const { group } = await mountEditor(tags('any', ['vip']));

        const remove = button(group, 'Remove (show to everyone)');

        expect(remove.title).toBe(
            'Show this text to everyone. Your text stays.',
        );

        remove.click();
        await flushPromises();

        expect(editor.getHTML()).toBe('<p>VIP text</p>');
        expect(document.querySelector('[role="group"]')).toBeNull();

        editor.commands.undo();
        await flushPromises();

        expect(editor.getHTML()).toContain('data-bm-condition');
    });

    it('marks a deleted tag in text and colour and says nobody sees it', async () => {
        const { group, text } = await mountEditor(tags('all', ['<b>gone</b>']));
        const deleted = [...header(group).querySelectorAll('span')].find(
            (item) => item.textContent === '(deleted)',
        );

        expect(text).toContain('has tag <b>gone</b> (deleted)');
        expect(header(group).querySelector('b')).toBeNull();
        expect(deleted?.className).toContain('--bm-warning');
        expect(text).toContain('Nobody sees this section now.');
        expect(group.getAttribute('aria-label')).toContain(
            'Nobody sees this section now.',
        );
    });

    it('marks an archived segment and says nobody sees it', async () => {
        const { text } = await mountEditor({ segment_id: 4 });

        expect(text).toContain('is in segment Old buyers (archived)');
        expect(text).toContain('Nobody sees this section now.');
    });

    // An old hand-written div can hold any JSON. It must not throw.
    it.each([
        ['bad JSON', '{not json'],
        ['a null value', tags('any', [null])],
    ])(
        'shows Invalid condition for %s and keeps the content',
        async (_, condition) => {
            const { group, text } = await mountEditor(condition);

            expect(text).toContain('Invalid conditionEdit or remove it.');
            expect(group.getAttribute('aria-label')).toBe(
                'Conditional section: invalid condition. Edit or remove it.',
            );
            expect(text).not.toContain('Shown only if');
            expect(group.textContent).toContain('VIP text');
            expect(editor.getHTML()).toContain(
                `data-bm-condition="${attr(condition)}"`,
            );
        },
    );

    it('marks nothing as deleted before the options load', async () => {
        options.value = null;
        const { text } = await mountEditor([
            ...tags('all', ['gone']),
            { connector: 'and', category: 'lists', mode: 'any', values: [12] },
        ]);

        expect(text).toContain('has tag gone and is on list …');
        expect(text).not.toContain('#12');
        expect(text).not.toContain('(deleted)');
        expect(text).not.toContain('Nobody sees');
    });
});
