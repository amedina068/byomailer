import { expect, test } from '@playwright/test';

import { ownerStorageState, unique } from './support';

test.use({ storageState: ownerStorageState });

test.describe('visual automation re-entry', () => {
    test('the builder saves the re-entry setting and locks it when live', async ({
        page,
    }) => {
        await page.goto('/visual-automations/create');
        await page.getByLabel('Automation name').fill(unique('e2e-reentry'));

        const mode = page.getByLabel('A contact can enter');
        const wait = page.getByLabel('Minimum wait');

        await expect(mode).toHaveValue('never');
        await expect(wait).toHaveCount(0);

        await mode.selectOption('after_exit');
        await expect(wait).toHaveValue('0');
        await wait.fill('30');
        await expect(
            page.getByText('A contact can enter again 30 days after'),
        ).toBeVisible();

        await page.getByRole('button', { name: 'Save automation' }).click();
        await expect(page).toHaveURL(/\/visual-automations\/\d+$/);

        await page.reload();
        await expect(mode).toHaveValue('after_exit');
        await expect(wait).toHaveValue('30');

        await page.getByRole('switch', { name: 'Live' }).click();
        await page.getByRole('button', { name: 'Go live' }).click();
        await expect(page.getByText('Live', { exact: true })).toBeVisible();

        await expect(mode).toBeDisabled();
        await expect(wait).toBeDisabled();
    });
});
