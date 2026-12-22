import { expect, test } from '@playwright/test';

import { ownerStorageState, seededContactEmail, unique } from './support';

test.use({ storageState: ownerStorageState });

// database/seeders/E2eSeeder.php writes this newsletter and its clicks.
const sentNewsletterTitle = 'E2E sent newsletter';
const blogReaderEmail = 'clicked.blog@example.com';

test.describe('tracked links', () => {
    test('the newsletter page shows the clicks of each link and filters the recipients by a link', async ({
        page,
    }) => {
        await page.goto('/newsletters');
        await page.getByText(sentNewsletterTitle).first().click();
        await expect(page).toHaveURL(/\/newsletters\/\d+$/);

        const namedRow = page.getByRole('button', { name: /black-friday/ });

        await expect(namedRow).toBeVisible();
        await expect(
            page.getByRole('button', { name: /example\.com\/blog/ }),
        ).toBeVisible();

        await namedRow.click();

        await expect(page).toHaveURL(/link=name%3Ablack-friday/);
        await expect(page.getByText(seededContactEmail)).toBeVisible();
        await expect(page.getByText(blogReaderEmail)).toHaveCount(0);

        await page.getByRole('button', { name: 'Clear link filter' }).click();

        await expect(page).not.toHaveURL(/link=/);
        await expect(page.getByText(blogReaderEmail)).toBeVisible();
    });

    test('a user names a link in the editor and the name stays after a save', async ({
        page,
    }) => {
        await page.goto('/visual-automations/create');
        await page.getByLabel('Automation name').fill(unique('e2e-named-link'));
        await page
            .locator('.vue-flow__node-action')
            .getByLabel('Do')
            .selectOption({ label: 'Send email' });
        await page.getByRole('button', { name: 'Save automation' }).click();
        await expect(page).toHaveURL(/\/visual-automations\/\d+$/);

        await page
            .locator('.vue-flow__node-action')
            .getByRole('button', { name: 'Write email' })
            .click();

        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Subject').fill('The sale starts now');
        await dialog.locator('.ProseMirror').click();
        await page.keyboard.type('Shop the sale');
        await page.keyboard.press('ControlOrMeta+a');
        await dialog.getByRole('button', { name: 'Add link' }).click();

        const linkDialog = page.getByRole('dialog', { name: 'Insert link' });
        await linkDialog.getByLabel('URL').fill('https://example.com/sale');
        await linkDialog.getByLabel('Link name').fill('Black Friday');
        await expect(linkDialog.getByText('Saved as')).toContainText(
            'black-friday',
        );
        await linkDialog.getByRole('button', { name: 'Insert link' }).click();
        await expect(linkDialog).toBeHidden();

        await expect(
            dialog.locator('.ProseMirror a[data-bm-link="black-friday"]'),
        ).toHaveText('Shop the sale');

        await dialog.getByRole('button', { name: 'Save email' }).click();
        await expect(dialog).toBeHidden();

        await page.getByRole('button', { name: 'Save automation' }).click();
        await expect(page.getByText('Automation saved.')).toBeVisible();
        await page.reload();
        await page
            .locator('.vue-flow__node-action')
            .getByRole('button', { name: 'Edit email' })
            .click();

        await expect(
            page
                .getByRole('dialog')
                .locator('.ProseMirror a[data-bm-link="black-friday"]'),
        ).toHaveText('Shop the sale');
    });
});
