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
            css.indexOf('@utility touch-hit-area'),
        );

        expect(utility).toContain('@variant touch');
        expect(utility).toContain('min-width: 2.75rem;');
        expect(utility).toContain('min-height: 2.75rem;');
    });

    it('gives a small control an invisible 44 x 44 px hit area on touch', () => {
        const utility = css.slice(css.indexOf('@utility touch-hit-area'));

        expect(utility).toContain('@variant touch');
        expect(utility).toContain('width: max(100%, 2.75rem);');
        expect(utility).toContain('height: max(100%, 2.75rem);');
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

    it('keeps the look of a switch and adds a touch hit area', () => {
        const classes = mount(Switch).get('[data-slot="switch"]').classes();

        expect(classes).toEqual(
            expect.arrayContaining(['touch-hit-area', 'h-5', 'w-9']),
        );
    });

    it('keeps the look of a checkbox and adds a touch hit area', () => {
        const classes = mount(Checkbox)
            .get('[data-slot="checkbox"]')
            .classes();

        expect(classes).toEqual(
            expect.arrayContaining(['touch-hit-area', 'size-4']),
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
