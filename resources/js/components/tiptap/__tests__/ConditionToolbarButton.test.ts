import type { Editor } from '@tiptap/core';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';

import TiptapEditor from '@/components/TiptapEditor.vue';
import type { ConditionOptions } from '@/lib/conditionFilters';

const OPTIONS: ConditionOptions = {
    tags: [{ name: 'vip' }],
    lists: [],
    topics: [],
    attribute_keys: [],
    segments: [
        { id: 3, name: 'Buyers', archived: false },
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

vi.mock('@/composables/useConditionOptions', () => ({
    useConditionOptions: () => ({
        options: ref(OPTIONS),
        loading: ref(false),
        error: ref(null),
        load: () => Promise.resolve(),
        refresh: () => Promise.resolve(),
    }),
}));

const LABEL = 'Show only to…';
const VIP =
    '[{&quot;connector&quot;:&quot;and&quot;,&quot;category&quot;:&quot;tags&quot;,&quot;mode&quot;:&quot;any&quot;,&quot;values&quot;:[&quot;vip&quot;]}]';

let wrapper: VueWrapper;
let html = '';

const mountEditor = async (
    content: string,
    props: Record<string, unknown> = {},
): Promise<Editor> => {
    html = content;
    wrapper = mount(TiptapEditor, {
        props: {
            modelValue: content,
            'onUpdate:modelValue': (value: string) => (html = value),
            ...props,
        },
        attachTo: document.body,
    });
    await flushPromises();

    return (
        document.querySelector('.ProseMirror') as HTMLElement & {
            editor: Editor;
        }
    ).editor;
};

/** Renders after the debounced editor state reaches Vue. */
const settle = async (): Promise<void> => {
    await new Promise((resolve) => requestAnimationFrame(resolve));
    await flushPromises();
};

const toolbarButton = (): HTMLButtonElement | undefined =>
    [...document.querySelectorAll('button')].find(
        (item) => item.textContent?.trim() === LABEL,
    );

const button = (text: string): HTMLButtonElement =>
    [...document.querySelectorAll('button')].find(
        (item) => item.textContent?.trim() === text,
    )!;

/** The dialog loads on the first open, through a dynamic import. */
const dialogOpens = async (): Promise<HTMLElement> => {
    await vi.waitFor(() =>
        expect(document.querySelector('[role="dialog"] select')).not.toBeNull(),
    );

    return document.querySelector<HTMLElement>('[role="dialog"]')!;
};

const choose = async (id: string, value: string): Promise<void> => {
    const element = document.querySelector<HTMLSelectElement>(`#${id}`)!;
    element.value = value;
    element.dispatchEvent(new Event('change'));
    await flushPromises();
};

/** Opens the dialog from the toolbar, picks the tag vip and applies it. */
const applyVip = async (): Promise<void> => {
    toolbarButton()!.click();
    await dialogOpens();
    await choose('tag-select-0-0', 'vip');
    button('Apply').click();
    await settle();
};

describe('ConditionToolbarButton', () => {
    beforeEach(() => {
        html = '';
    });

    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
    });

    it('wraps the selected blocks, and undo restores them', async () => {
        const editor = await mountEditor('<p>One</p><p>Two</p><p>Three</p>');
        editor.commands.setTextSelection({ from: 2, to: 7 });
        await settle();

        expect(toolbarButton()!.title).toBe(
            'Show the selected blocks only to some contacts.',
        );

        await applyVip();

        expect(html).toContain(`<div data-bm-condition="${VIP}"><p style=`);
        expect(html.indexOf('Two')).toBeLessThan(html.indexOf('</div>'));
        expect(html.indexOf('Three')).toBeGreaterThan(html.indexOf('</div>'));

        editor.commands.undo();
        await settle();

        expect(html).not.toContain('data-bm-condition');
    });

    it('wraps the block at the cursor when nothing is selected, and says so', async () => {
        const editor = await mountEditor('<p>One</p><p>Two</p>');
        editor.commands.setTextSelection(7);
        await settle();

        expect(toolbarButton()!.title).toBe(
            'Show the block at the cursor only to some contacts.',
        );

        await applyVip();

        expect(html.indexOf('One')).toBeLessThan(
            html.indexOf('data-bm-condition'),
        );
        expect(html.indexOf('Two')).toBeGreaterThan(
            html.indexOf('data-bm-condition'),
        );
    });

    it('is pressed inside a section and not pressed outside it', async () => {
        const editor = await mountEditor(
            `<div data-bm-condition="${VIP}"><p>In</p></div><p>Out</p>`,
        );
        editor.commands.setTextSelection(3);
        await settle();

        expect(toolbarButton()!.getAttribute('aria-pressed')).toBe('true');

        editor.commands.setTextSelection(editor.state.doc.content.size - 1);
        await settle();

        expect(toolbarButton()!.getAttribute('aria-pressed')).toBe('false');
    });

    it('updates the section that asked for the edit', async () => {
        await mountEditor(
            '<p>Before</p><div data-bm-condition="{&quot;segment_id&quot;:3}"><p>In</p></div>',
        );

        button('Edit who sees this').click();
        await dialogOpens();

        expect(
            document.querySelector<HTMLSelectElement>('#condition-segment')!
                .value,
        ).toBe('3');

        await choose('condition-segment', '4');
        button('Apply').click();
        await settle();

        expect(html).toContain(
            '<div data-bm-condition="{&quot;segment_id&quot;:4}">',
        );
        expect(html.match(/data-bm-condition/g)).toHaveLength(1);
    });

    it('removes the condition and keeps the text', async () => {
        await mountEditor(`<div data-bm-condition="${VIP}"><p>In</p></div>`);

        button('Remove (show to everyone)').click();
        await settle();

        expect(html).not.toContain('data-bm-condition');
        expect(html).toContain('In');
    });

    it('is disabled with a reason where no block can be wrapped', async () => {
        const editor = await mountEditor('<ul><li><p>Item</p></li></ul>');
        editor.commands.setTextSelection(3);
        await settle();

        const item = toolbarButton()!;
        expect(item.getAttribute('aria-disabled')).toBe('true');
        expect(item.title).toBe(
            'No block here can take a section. Select whole blocks, or move the cursor out of the list.',
        );

        item.click();
        await flushPromises();

        expect(document.querySelector('[role="dialog"]')).toBeNull();
    });

    it('is reachable by keyboard and gets the focus back when the dialog closes', async () => {
        await mountEditor('<p>One</p>');

        const item = toolbarButton()!;
        expect(item.tagName).toBe('BUTTON');
        expect(item.disabled).toBe(false);
        expect(item.tabIndex).toBe(0);

        item.focus();
        item.click();
        const dialog = await dialogOpens();
        expect(dialog.contains(document.activeElement)).toBe(true);

        document.activeElement!.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
        );
        await settle();

        expect(document.querySelector('[role="dialog"]')).toBeNull();
        expect(document.activeElement).toBe(toolbarButton());
        expect(html).not.toContain('data-bm-condition');
    });

    it.each([
        ['an email template', { mode: 'template' }],
        ['a block', { allowConditions: false }],
    ])('is hidden in %s', async (_name, props) => {
        await mountEditor('<p>One</p>', props);

        expect(toolbarButton()).toBeUndefined();
    });
});
