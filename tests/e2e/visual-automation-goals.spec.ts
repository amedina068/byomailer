import { expect, test } from '@playwright/test';

import { ownerStorageState, seededTagName, unique } from './support';

test.use({ storageState: ownerStorageState });

test.describe('visual automation goals and exit conditions', () => {
    test('the builder saves a goal and an exit condition and locks them when live', async ({
        page,
    }) => {
        await page.goto('/visual-automations/create');
        await page.getByLabel('Automation name').fill(unique('e2e-goals'));

        const panel = page.getByRole('group', {
            name: 'Goals and exit conditions',
        });
        await expect(panel.getByText('No goals.')).toBeVisible();

        await panel.getByRole('button', { name: 'Add goal' }).click();
        await panel.getByLabel('Type of goal 1').selectOption('has_tag');
        await panel
            .getByLabel('Record of goal 1')
            .selectOption({ label: seededTagName });

        await panel.getByRole('button', { name: 'Add exit condition' }).click();
        await panel.getByRole('button', { name: 'Add exit condition' }).click();
        await expect(
            panel.getByLabel('Type of exit condition 2'),
        ).toBeVisible();
        await panel
            .getByRole('button', { name: 'Remove exit condition 2' })
            .click();
        await expect(panel.getByLabel('Type of exit condition 2')).toHaveCount(
            0,
        );

        await page.getByRole('button', { name: 'Save automation' }).click();
        await expect(page).toHaveURL(/\/visual-automations\/\d+$/);

        await page.reload();
        const goalType = panel.getByLabel('Type of goal 1');
        await expect(goalType).toHaveValue('has_tag');
        await expect(
            panel.getByLabel('Record of goal 1').locator('option:checked'),
        ).toHaveText(seededTagName);
        await expect(
            panel.getByLabel('Type of exit condition 1'),
        ).toBeVisible();

        await page.getByRole('switch', { name: 'Live' }).click();
        await page.getByRole('button', { name: 'Go live' }).click();
        await expect(page.getByText('Live', { exact: true })).toBeVisible();

        await expect(goalType).toBeDisabled();
        await expect(
            panel.getByRole('button', { name: 'Add goal' }),
        ).toBeDisabled();

        await page.getByRole('link', { name: /enrolled/ }).click();
        await expect(page.getByText('Met a goal')).toBeVisible();
        await expect(page.getByText('Met an exit condition')).toBeVisible();
    });
});
