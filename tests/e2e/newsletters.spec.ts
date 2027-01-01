import { expect, test, type Page } from '@playwright/test';

import { ownerStorageState } from './support';

test.use({ storageState: ownerStorageState });

async function draftCount(page: Page): Promise<number> {
    await page.goto('/newsletters');
    const tab = page.getByRole('button', { name: /^Draft \d+$/ });

    return Number((await tab.innerText()).match(/\d+/)?.[0]);
}

test.describe('a new newsletter', () => {
    test('the button makes one draft and opens the editor', async ({
        page,
    }) => {
        const before = await draftCount(page);

        await page.getByRole('button', { name: 'New newsletter' }).click();

        await expect(page).toHaveURL(/\/newsletters\/\d+\/content$/);
        expect(await draftCount(page)).toBe(before + 1);
    });

    test('a link from another site opens the list and makes no draft', async ({
        page,
        baseURL,
    }) => {
        const before = await draftCount(page);

        await page.route('http://other-site.example/', (route) =>
            route.fulfill({
                contentType: 'text/html',
                body: `<a href="${baseURL}/newsletters/create">Open</a>`,
            }),
        );
        await page.goto('http://other-site.example/');
        await page.getByRole('link', { name: 'Open' }).click();

        await expect(page).toHaveURL(/\/newsletters$/);
        expect(await draftCount(page)).toBe(before);
    });
});
