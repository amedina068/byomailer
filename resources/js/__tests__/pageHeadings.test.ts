/// <reference types="node" />
import { readdirSync, readFileSync } from 'node:fs';
import { join, relative } from 'node:path';

import { describe, expect, it } from 'vitest';

// Vitest runs from the repository root.
const pagesRoot = 'resources/js/pages';

/** Folders under pages/ that hold parts of a page, not pages. */
const partialFolders = [
    'settings/identities/show/',
    'settings/identities/wizard/',
];

/** Layouts that render the page title as the h1. */
const layoutsWithHeading = [
    '@/layouts/AuthLayout.vue',
    '@/layouts/onboarding/OnboardingLayout.vue',
];

function pageFiles(folder: string): string[] {
    return readdirSync(folder, { withFileTypes: true }).flatMap((entry) => {
        const path = join(folder, entry.name);

        if (entry.isDirectory()) {
            return entry.name === '__tests__' ? [] : pageFiles(path);
        }

        return entry.name.endsWith('.vue') ? [path] : [];
    });
}

const pages = pageFiles(pagesRoot)
    .map((path) => relative(pagesRoot, path))
    .filter(
        (page) => !partialFolders.some((folder) => page.startsWith(folder)),
    );

/**
 * A screen reader user jumps to the h1 to find the page title. Each page
 * must render one, itself or through its layout.
 */
describe('page headings', () => {
    it('finds the pages', () => {
        expect(pages.length).toBeGreaterThan(50);
    });

    for (const page of pages) {
        it(`${page} has an h1`, () => {
            const source = readFileSync(join(pagesRoot, page), 'utf8');
            const template = source.slice(source.indexOf('<template>'));
            const hasOwnHeading =
                /<h1[\s>]/.test(template) ||
                /<AppLayout[^>]*\stitle=/.test(template);
            const hasLayoutHeading = layoutsWithHeading.some((layout) =>
                source.includes(`from '${layout}'`),
            );

            expect(hasOwnHeading || hasLayoutHeading).toBe(true);
        });
    }
});
