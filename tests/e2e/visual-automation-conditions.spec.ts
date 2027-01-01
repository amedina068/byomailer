import { expect, type Page, test } from '@playwright/test';

import { ownerStorageState, unique } from './support';

test.use({ storageState: ownerStorageState });

// The data of the first condition that the server saved.
async function savedCondition(page: Page): Promise<Record<string, unknown>> {
    return page.evaluate(() => {
        const script = document.querySelector('script[data-page]');
        const workflow = JSON.parse(script!.textContent!).props.automation
            .workflow as {
            nodes: Array<{ type: string; data: Record<string, unknown> }>;
        };
        return workflow.nodes.find((n) => n.type === 'condition')!.data;
    });
}

const condition = (page: Page) => page.locator('.vue-flow__node-condition');

const field = (page: Page, label: string) =>
    condition(page).getByLabel(label, { exact: true });

async function save(page: Page): Promise<void> {
    await page.getByRole('button', { name: 'Save automation' }).click();
}

async function createWithCondition(page: Page, type: string): Promise<void> {
    await page.goto('/visual-automations/create');
    await page
        .getByLabel('Automation name')
        .fill(unique('e2e-condition-types'));
    await page.getByRole('button', { name: 'Add step' }).first().click();
    await page
        .getByRole('dialog')
        .getByRole('button', { name: /^Condition/ })
        .click();
    await expect(condition(page)).toHaveCount(1);
    await field(page, 'If contact').selectOption(type);
}

async function fillAndLeave(page: Page, label: string, value: string) {
    await field(page, label).fill(value);
    await field(page, label).press('Tab');
}

test.describe('visual automation condition types', () => {
    test('a random split shows the share of each branch and saves the percent', async ({
        page,
    }) => {
        await createWithCondition(page, 'random_split');
        await fillAndLeave(page, 'Send', '30');

        await expect(condition(page)).toContainText('Yes (30%)');
        await expect(condition(page)).toContainText('No (70%)');
        await expect(
            page.getByRole('button', {
                name: 'Add step to the No (70%) branch',
            }),
        ).toBeVisible();

        await save(page);
        await expect(page).toHaveURL(/\/visual-automations\/\d+$/);
        await page.reload();

        expect(await savedCondition(page)).toMatchObject({
            condition_type: 'random_split',
            percent: 30,
            value: null,
        });
    });

    test('an attribute condition checks the value in the browser before it saves', async ({
        page,
    }) => {
        await createWithCondition(page, 'attribute');
        await fillAndLeave(page, 'Attribute', 'plan');
        await field(page, 'Comparison').selectOption('greater_than');
        await fillAndLeave(page, 'Value', 'ten');

        await save(page);

        await expect(condition(page).getByRole('alert')).toContainText(
            'Enter a number to compare with.',
        );
        await expect(page).toHaveURL(/\/visual-automations\/create$/);

        await fillAndLeave(page, 'Value', '10');
        await save(page);
        await expect(page).toHaveURL(/\/visual-automations\/\d+$/);
        await page.reload();

        expect(await savedCondition(page)).toMatchObject({
            condition_type: 'attribute',
            attribute_key: 'plan',
            operator: 'greater_than',
            attribute_value: '10',
        });
    });

    test('an engagement condition saves a window with any email', async ({
        page,
    }) => {
        await createWithCondition(page, 'opened_email');

        await expect(field(page, 'From sequence')).toHaveValue('');
        await expect(
            page.locator('.vue-flow__node-action').getByText('Target', {
                exact: true,
            }),
        ).toBeVisible();
        await expect(field(page, 'In the last')).toHaveValue('30');
        await fillAndLeave(page, 'In the last', '400');
        await expect(field(page, 'In the last')).toHaveValue('365');

        await save(page);
        await expect(page).toHaveURL(/\/visual-automations\/\d+$/);
        await page.reload();

        expect(await savedCondition(page)).toMatchObject({
            condition_type: 'opened_email',
            days: 365,
            value: null,
        });
    });
});
