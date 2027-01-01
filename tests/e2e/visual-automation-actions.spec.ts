import { expect, type Page, test } from '@playwright/test';

import { ownerStorageState, unique } from './support';

test.use({ storageState: ownerStorageState });

interface SavedNode {
    id: string;
    type: string;
    data?: Record<string, unknown>;
}

// The action of the default workflow, as the server sent it on the last load.
async function savedAction(page: Page): Promise<SavedNode> {
    return page.evaluate(() => {
        const script = document.querySelector('script[data-page]');
        const nodes: SavedNode[] = JSON.parse(script!.textContent!).props
            .automation.workflow.nodes;

        return nodes.find((node) => node.type === 'action')!;
    });
}

const actionNode = (page: Page) => page.locator('.vue-flow__node-action');

async function createAutomation(page: Page, name: string): Promise<void> {
    await page.goto('/visual-automations/create');
    await page.getByLabel('Automation name').fill(name);
}

async function chooseAction(page: Page, label: string): Promise<void> {
    await actionNode(page).getByLabel('Do').selectOption({ label });
}

async function saveNew(page: Page): Promise<void> {
    await page.getByRole('button', { name: 'Save automation' }).click();
    await expect(page).toHaveURL(/\/visual-automations\/\d+$/);
    await expect(page.getByText('Automation created.')).toBeVisible();
}

test.describe('visual automation actions', () => {
    test('set attribute saves its attribute and value', async ({ page }) => {
        await createAutomation(page, unique('e2e-set-attribute'));
        await chooseAction(page, 'Set attribute');

        await actionNode(page).getByLabel('Attribute').fill('plan');
        await actionNode(page).getByLabel('Value').fill('pro');
        await actionNode(page).getByLabel('Value').press('Tab');
        await saveNew(page);
        await page.reload();

        expect((await savedAction(page)).data).toEqual({
            action_type: 'set_attribute',
            value: null,
            attribute_key: 'plan',
            attribute_value: 'pro',
        });
    });

    test('exit automation needs no target', async ({ page }) => {
        await createAutomation(page, unique('e2e-exit'));
        await chooseAction(page, 'Exit automation');

        await expect(
            actionNode(page).getByText('The contact leaves this automation'),
        ).toBeVisible();
        await saveNew(page);
        await page.reload();

        expect((await savedAction(page)).data?.action_type).toBe(
            'exit_automation',
        );
    });

    test('a webhook needs a public https address', async ({ page }) => {
        await createAutomation(page, unique('e2e-webhook'));
        await chooseAction(page, 'Send webhook');
        const url = actionNode(page).getByLabel('URL');

        await url.fill('http://example.com/in');
        await url.press('Tab');
        await page.getByRole('button', { name: 'Save automation' }).click();
        await expect(actionNode(page).getByRole('alert')).toContainText(
            'Enter an address that starts with https://.',
        );

        // The browser cannot check DNS. The server refuses a local address.
        await url.fill('https://127.0.0.1/in');
        await url.press('Tab');
        await page.getByRole('button', { name: 'Save automation' }).click();
        await expect(actionNode(page).getByRole('alert')).toContainText(
            'public https address',
        );
        await expect(page).toHaveURL(/\/visual-automations\/create$/);
    });

    test('start another automation, then refuse to delete the target', async ({
        page,
    }) => {
        const targetName = unique('e2e-target');
        await createAutomation(page, targetName);
        await saveNew(page);
        const targetId = Number(page.url().split('/').pop());

        await createAutomation(page, unique('e2e-starter'));
        await chooseAction(page, 'Start another automation');
        await actionNode(page)
            .getByLabel('Target')
            .selectOption({ label: `${targetName} (draft)` });
        await expect(
            actionNode(page).getByText('This automation is a draft.'),
        ).toBeVisible();
        await saveNew(page);
        await page.reload();

        expect((await savedAction(page)).data).toMatchObject({
            action_type: 'start_automation',
            value: targetId,
        });

        await page.goto('/visual-automations');
        await page
            .getByRole('link', { name: targetName, exact: true })
            .locator(
                'xpath=ancestor::div[.//button[normalize-space()="Delete"]][1]',
            )
            .getByRole('button', { name: 'Delete' })
            .click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: 'Delete' })
            .click();

        await expect(
            page.getByText('These items use the automation'),
        ).toBeVisible();
        await expect(
            page.getByRole('link', { name: targetName, exact: true }),
        ).toBeVisible();
    });
});
