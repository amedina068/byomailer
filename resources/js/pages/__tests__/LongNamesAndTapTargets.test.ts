import { readFileSync } from 'node:fs';

import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth: { timezone: 'UTC' } } }),
    Head: defineComponent({ template: '<span />' }),
    Link: defineComponent({
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    }),
    InfiniteScroll: defineComponent({ template: '<div><slot /></div>' }),
    router: { visit: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: defineComponent({ template: '<main><slot /></main>' }),
}));
vi.mock('@/components/templates/HtmlPreview.vue', () => ({
    default: defineComponent({ template: '<div />' }),
}));

import SegmentRow from '@/components/segments/SegmentRow.vue';
import TagRow from '@/components/tags/TagRow.vue';

import BlocksIndex from '../blocks/Index.vue';
import ListsIndex from '../lists/Index.vue';
import TemplatesIndex from '../templates/Index.vue';

const LONG_NAME = `qa-${'x'.repeat(120)}-long-token-name`;
const DATE = '2026-12-17T10:00:00Z';

/** The name wraps inside a capped width, so the row actions stay near. */
const expectWrappedName = (classes: string[]): void => {
    expect(classes).toEqual(
        expect.arrayContaining(['block', 'max-w-48', 'wrap-break-word']),
    );
};

/** The box itself grows to 44 x 44 px on touch, and the icon stays in the middle. */
const expectCenteredTouchTarget = (tag: string): void => {
    for (const name of [
        'touch-target',
        'inline-flex',
        'items-center',
        'justify-center',
    ]) {
        expect(tag).toMatch(new RegExp(`class="[^"]*(?<![\\w:-])${name}\\b`));
    }

    expect(tag).not.toContain('touch-hit-area');
};

const textButton = (
    wrapper: ReturnType<typeof mount>,
    selector: string,
    label: string,
) => wrapper.findAll(selector).find((item) => item.text() === label)!;

describe('long names in lists', () => {
    it('wraps a long tag name', () => {
        const wrapper = mount(TagRow, {
            props: { tag: { id: 1, name: LONG_NAME, created_at: DATE } },
        });

        expectWrappedName(wrapper.get('td span').classes());
        expect(wrapper.text()).toContain(LONG_NAME);
    });

    it('wraps a long list name and makes View a touch target', () => {
        const wrapper = mount(ListsIndex, {
            props: {
                lists: [
                    { id: 1, uuid: 'a', name: LONG_NAME, created_at: DATE },
                ],
            },
        });

        expectWrappedName(wrapper.get('tbody td span').classes());
        expect(textButton(wrapper, 'a', 'View').classes()).toContain(
            'touch-target',
        );
    });

    it('wraps a long block name and its usage tag, and spaces Edit from Delete', () => {
        const wrapper = mount(BlocksIndex, {
            global: { stubs: { ConfirmDialog: true } },
            props: {
                blocks: [
                    {
                        id: 1,
                        uuid: 'a',
                        name: LONG_NAME,
                        html_content: '<p>Hi</p>',
                        created_at: DATE,
                        updated_at: DATE,
                    },
                ],
            },
        });

        expectWrappedName(wrapper.get('tbody td span').classes());
        expectWrappedName(wrapper.get('tbody td code').classes());

        const edit = textButton(wrapper, 'a', 'Edit');
        const remove = textButton(wrapper, 'button', 'Delete');
        expect(edit.classes()).toContain('touch-target');
        expect(remove.classes()).toContain('touch-target');
        expect(remove.element.parentElement!.classList).toContain(
            'touch:gap-4',
        );
    });

    it('caps a long segment name, shows it in full on hover, and makes Archive a touch target', () => {
        const wrapper = mount(SegmentRow, {
            props: {
                segment: {
                    id: 7,
                    name: LONG_NAME,
                    description: null,
                    filters: [],
                },
                count: 12,
                viewUrl: '/segments/7',
            },
        });
        const name = wrapper.get('td a');

        expect(name.attributes('href')).toBe('/segments/7');
        expect(name.classes()).toContain('truncate');
        expect(name.attributes('title')).toBe(LONG_NAME);
        expect(name.element.parentElement!.classList).toContain('max-w-48');
        expect(
            wrapper.get('button[aria-label="Archive segment"]').classes(),
        ).toContain('touch-target');
    });
});

describe('row actions on touch', () => {
    it('makes the template card actions touch targets with space between them', () => {
        const wrapper = mount(TemplatesIndex, {
            props: {
                showingArchived: false,
                archivedCount: 0,
                templates: {
                    data: [
                        {
                            id: 1,
                            name: LONG_NAME,
                            html_content: '<p>Hi</p>',
                            is_default: false,
                            is_system: false,
                            archived_at: null,
                            created_at: DATE,
                            updated_at: DATE,
                        },
                    ],
                },
            },
        });

        const edit = textButton(wrapper, 'a', 'Edit');
        expect(edit.classes()).toContain('touch-target');
        expect(textButton(wrapper, 'button', 'Duplicate').classes()).toContain(
            'touch-target',
        );
        expect(textButton(wrapper, 'button', 'Archive').classes()).toContain(
            'touch-target',
        );
        expect(
            wrapper.get('button[title="Set as default"]').classes(),
        ).toContain('touch-target');
        expect(edit.element.parentElement!.classList).toContain('touch:gap-4');
    });

    // QA S-11b: a tap area that the element box does not include measures 16 x 16 px.
    it('shows the edit name button on touch and makes its box a touch target', () => {
        const page = readFileSync(
            'resources/js/pages/sequences/Show.vue',
            'utf8',
        );
        const [editName] = page.match(/<button[^>]*title="Edit name"/)!;

        expectCenteredTouchTarget(editName);
        expect(editName).toContain('sm:pointer-fine:opacity-0');
        expect(editName).not.toMatch(/class="[^"]*(?<!:)opacity-0/);

        const cards = readFileSync(
            'resources/js/components/sequences/SequenceStatCards.vue',
            'utf8',
        );

        expect(cards).toMatch(
            /class="[^"]*\btouch-target\b[^"]*"[^>]*>\s*View more/,
        );
    });

    it('makes the box of the edit title button of a newsletter a touch target', () => {
        const page = readFileSync(
            'resources/js/pages/newsletters/Show.vue',
            'utf8',
        );
        const [editTitle] = page.match(/<button[^>]*title="Edit title"/)!;

        expectCenteredTouchTarget(editTitle);
    });
});

describe('more tap targets on touch (QA S-11b)', () => {
    it.each(['newsletters/Index.vue', 'sequences/Index.vue'])(
        'makes each status filter pill on %s a touch target',
        (page) => {
            const [pill] = readFileSync(
                `resources/js/pages/${page}`,
                'utf8',
            ).match(/<button\s+v-for="tab in statusTabs"[^>]*>/)!;

            expect(pill).toMatch(/class="[^"]*\btouch-target\b/);
        },
    );

    it('makes Use template and Remove template on the newsletter content step touch targets', () => {
        const page = readFileSync(
            'resources/js/pages/newsletters/Create.vue',
            'utf8',
        );

        for (const handler of ['openTemplatePicker\\(\\)', 'removeTemplate']) {
            const [button] = page.match(
                new RegExp(`<button[^>]*@click="${handler}"`),
            )!;

            expect(button).toMatch(/class="[^"]*\btouch-target\b/);
            expect(button).toMatch(/class="[^"]*\binline-flex\b/);
        }
    });
});

describe('touch spacing and full labels (QA S-15)', () => {
    const page = (path: string): string =>
        readFileSync(`resources/js/${path}`, 'utf8');

    it.each(['newsletters/Index.vue', 'sequences/Index.vue'])(
        'puts 8 px between the status filter pills on %s on touch',
        (path) => {
            const source = page(`pages/${path}`);
            const pills = source.indexOf('v-for="tab in statusTabs"');
            const row = source.lastIndexOf('<div', pills);
            const [tag] = source.slice(row).match(/<div[^>]*>/)!;

            expect(tag).toMatch(/class="[^"]*(?<![\w-])touch:gap-2\b/);
        },
    );

    it('puts 8 px between Active and Archived on the segments page on touch', () => {
        const [row] = page('pages/segments/Index.vue').match(
            /<div\s+v-if="archivedCount > 0 \|\| showingArchived"[^>]*>/,
        )!;

        expect(row).toMatch(/class="[^"]*(?<![\w-])touch:gap-2\b/);
    });

    it('makes the Light, Dark and System buttons touch targets', () => {
        const tabs = page('components/AppearanceTabs.vue');
        const [button] = tabs.match(/'flex [^']*rounded-md[^']*'/)!;

        expect(button.split(/[' ]/)).toContain('touch-target');
        expect(tabs).toMatch(/class="[^"]*(?<![\w-])touch:gap-2\b/);
    });

    it('shows the full label of each newsletter stat card', () => {
        const show = page('pages/newsletters/Show.vue');
        const [grid] = show.match(/<div\s+class="grid grid-cols-2[^"]*"/)!;
        const [label] = show.match(
            /<p\s+class="[^"]*"[^>]*>\s*\{\{ card\.label \}\}/,
        )!;

        // Eight cards in one row cut "Deliverability" at 1280 px.
        expect(grid).not.toMatch(/\bxl:grid-cols-8\b/);
        expect(grid).toMatch(/\b2xl:grid-cols-8\b/);
        expect(label).not.toMatch(/\btruncate\b/);
        expect(label).toMatch(/\bwrap-break-word\b/);
    });
});
