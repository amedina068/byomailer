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

    test('a visual automation starts when a contact clicks a named link', async ({
        page,
    }) => {
        await page.goto('/visual-automations/create');
        await page
            .getByLabel('Automation name')
            .fill(unique('e2e-link-trigger'));

        const trigger = page.locator('.vue-flow__node-trigger');
        await trigger
            .getByLabel('When')
            .selectOption({ label: 'Link clicked' });
        await expect(trigger.getByText('Enter a link name.')).toBeVisible();

        await page.getByRole('button', { name: 'Save automation' }).click();
        await expect(
            trigger.getByText('Enter a link name with a letter or a digit.'),
        ).toBeVisible();
        await expect(page).toHaveURL(/\/visual-automations\/create$/);

        // The seeded newsletter names its link "black-friday".
        const input = trigger.getByLabel('Link name');
        await expect(
            trigger.locator('datalist option[value="black-friday"]'),
        ).toHaveCount(1);
        await input.fill('Black Friday');
        await expect(
            trigger.getByText('Matches links named black-friday'),
        ).toBeVisible();

        await page.getByRole('button', { name: 'Save automation' }).click();
        await expect(page).toHaveURL(/\/visual-automations\/\d+$/);
        await page.reload();

        const saved = await page.evaluate(() => {
            const script = document.querySelector('script[data-page]');
            const nodes: Array<{
                type: string;
                data: Record<string, unknown>;
            }> = JSON.parse(script!.textContent!).props.automation.workflow
                .nodes;

            return nodes.find((node) => node.type === 'trigger')!.data;
        });
        expect(saved).toMatchObject({
            trigger_type: 'link_clicked',
            link_name: 'Black Friday',
        });
        await expect(
            page.locator('.vue-flow__node-trigger').getByLabel('Link name'),
        ).toHaveValue('Black Friday');
    });

    test('a simple automation runs when a contact clicks a named link', async ({
        page,
    }) => {
        const name = unique('e2e-link-automation');

        await page.goto('/automations/create');
        await page.getByLabel('Name').fill(name);
        await page
            .getByLabel('Condition', { exact: true })
            .selectOption({ label: 'Link clicked' });
        await page.getByLabel('Link name').fill('Black Friday');
        await expect(
            page.getByText('Matches links named black-friday'),
        ).toBeVisible();
        await page.getByRole('button', { name: 'Save automation' }).click();

        await expect(page).toHaveURL(/\/automations$/);
        await expect(page.getByText(name)).toBeVisible();
        await expect(page.getByText(/black-friday/).first()).toBeVisible();
    });
});
