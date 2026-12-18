import { readFileSync } from 'node:fs';

import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@/components/ui/sidebar/utils', async (importOriginal) => ({
    ...(await importOriginal<object>()),
    useSidebar: () => ({
        isMobile: true,
        state: 'collapsed',
        toggleSidebar: vi.fn(),
    }),
}));

import { BreadcrumbLink } from '@/components/ui/breadcrumb';
import { buttonVariants } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import SidebarTrigger from '@/components/ui/sidebar/SidebarTrigger.vue';
import { sidebarMenuButtonVariants } from '@/components/ui/sidebar';
import { Switch } from '@/components/ui/switch';

const css = readFileSync('resources/css/app.css', 'utf8');
const source = (path: string): string =>
    readFileSync(`resources/js/${path}`, 'utf8');

/** The class attribute of each `<button` tag in a piece of a template. */
const buttonClasses = (template: string): string[] =>
    [...template.matchAll(/<button\b[^>]*?\sclass="([^"]*)"/g)].map(
        (match) => match[1],
    );

describe('touch target utilities', () => {
    it('defines a touch variant for a coarse pointer or a phone width', () => {
        expect(css).toContain(
            '@custom-variant touch (@media (pointer: coarse) or (width < 40rem));',
        );
    });

    it('makes a touch target at least 44 x 44 px on touch', () => {
        const utility = css.slice(
            css.indexOf('@utility touch-target'),
            css.indexOf('@theme inline'),
        );

        expect(utility).toContain('@variant touch');
        expect(utility).toContain('min-width: 2.75rem;');
        expect(utility).toContain('min-height: 2.75rem;');
    });

    // QA S-11b: a tap area outside the element box measures as the small box.
    it('has no invisible hit area utility', () => {
        expect(css).not.toContain('touch-hit-area');
    });

    it('makes each text field and select 44 px high on touch', () => {
        const rule = css.slice(
            css.indexOf('A text field or a select'),
            css.indexOf('@theme inline'),
        );

        expect(rule).toContain('@layer base');
        expect(rule).toMatch(/:where\(\s*input:not\(/);
        expect(rule).toMatch(/select\s*\)/);
        for (const type of ['checkbox', 'radio', 'hidden', 'file']) {
            expect(rule).toContain(`[type='${type}']`);
        }
        expect(rule).toContain('@variant touch');
        expect(rule).toContain('min-height: 2.75rem;');
    });
});

describe('shared controls on touch', () => {
    it.each(['default', 'sm', 'lg', 'icon', 'icon-sm', 'icon-lg'] as const)(
        'makes a %s button a touch target',
        (size) => {
            expect(buttonVariants({ size }).split(' ')).toContain(
                'touch-target',
            );
        },
    );

    it('keeps the compact desktop size of the sidebar toggle and makes it a touch target', () => {
        const classes = mount(SidebarTrigger).classes();

        expect(classes).toEqual(
            expect.arrayContaining(['touch-target', 'h-7', 'w-7']),
        );
    });

    it('makes a sidebar menu item a touch target', () => {
        expect(sidebarMenuButtonVariants().split(' ')).toContain(
            'touch-target',
        );
    });

    // QA S-11b: the switch measured 36 x 20 px on a phone.
    it('makes the switch box 44 x 44 px on touch and keeps the look of the track', () => {
        const wrapper = mount(Switch);
        const root = wrapper.get('[role="switch"]');
        const track = root.get('[data-slot="switch-track"]');

        expect(root.attributes('data-slot')).toBe('switch');
        expect(root.classes()).toEqual(
            expect.arrayContaining([
                'touch:size-11',
                'inline-flex',
                'items-center',
                'justify-center',
            ]),
        );
        expect(root.classes()).not.toContain('h-5');
        expect(root.classes()).not.toContain('touch-hit-area');
        expect(track.classes()).toEqual(
            expect.arrayContaining([
                'h-5',
                'w-9',
                'rounded-full',
                'group-data-[state=checked]/switch:bg-primary',
                'group-focus-visible/switch:ring-2',
            ]),
        );
        expect(track.find('[data-state]').exists()).toBe(true);
    });

    // QA S-11b: the contact checkboxes measured 16 x 16 px on a phone.
    it('makes the checkbox box 44 x 44 px on touch and keeps the 16 px look', async () => {
        const wrapper = mount(Checkbox, { props: { modelValue: true } });
        const root = wrapper.get('[role="checkbox"]');
        const box = root.get('[data-slot="checkbox-box"]');

        expect(root.attributes('data-slot')).toBe('checkbox');
        expect(root.classes()).toEqual(
            expect.arrayContaining([
                'touch:size-11',
                'inline-flex',
                'items-center',
                'justify-center',
            ]),
        );
        expect(root.classes()).not.toContain('size-4');
        expect(root.classes()).not.toContain('touch-hit-area');
        expect(box.classes()).toEqual(
            expect.arrayContaining([
                'size-4',
                'border',
                'group-data-[state=checked]/checkbox:bg-primary',
                'group-focus-visible/checkbox:ring-[3px]',
            ]),
        );
        expect(
            box.find('[data-slot="checkbox-indicator"]').exists(),
        ).toBe(true);
    });

    // QA S-11b: the search and form fields measured 32 to 38 px high.
    it('leaves the touch height of a text field to the base rule', () => {
        const input = mount(Input).get('input');

        expect(input.attributes('data-slot')).toBe('input');
        expect(input.classes().filter((name) => name.includes('min-h'))).toEqual(
            [],
        );
    });

    it('makes a breadcrumb link a touch target', () => {
        const classes = mount(BreadcrumbLink, {
            props: { href: '/lists' },
            slots: { default: 'Lists' },
        }).classes();

        expect(classes).toContain('touch-target');
    });
});

describe('editor toolbar on touch', () => {
    it('makes each toolbar button a touch target and adds space between them', () => {
        const editor = source('components/TiptapEditor.vue');
        const toolbar = editor.slice(
            editor.indexOf('<div class="tiptap-editor'),
            editor.indexOf('<span v-if="uploading"'),
        );
        const classes = buttonClasses(toolbar);

        expect(classes).toHaveLength(19);
        classes.forEach((value) => expect(value).toContain('touch-target'));
        expect(toolbar).toContain('gap-1 border-b border-border p-2 touch:gap-2');
    });

    // QA S-11b: "Show only to…" measured 111 x 24 px on a phone.
    it('makes the Show only to button a touch target', () => {
        const [button] = buttonClasses(
            source('components/tiptap/ConditionToolbarButton.vue'),
        );

        expect(button.split(' ')).toContain('touch-target');
    });

    it.each(['BlockTypeMenu', 'FontFamilyMenu', 'FontSizeMenu', 'ColorMenu'])(
        'makes the %s trigger a touch target',
        (menu) => {
            const [trigger] = buttonClasses(
                source(`components/tiptap/${menu}.vue`),
            );

            expect(trigger).toContain('touch-target');
        },
    );
});
