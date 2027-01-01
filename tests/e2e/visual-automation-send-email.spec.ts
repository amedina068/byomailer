import { expect, type Page, test } from '@playwright/test';

import { ownerStorageState, unique } from './support';

test.use({ storageState: ownerStorageState });

interface SavedNode {
    id: string;
    type: string;
    data?: Record<string, unknown>;
}

// The action of the workflow, as the server sent it on the last load.
async function savedAction(page: Page): Promise<SavedNode> {
    return page.evaluate(() => {
        const script = document.querySelector('script[data-page]');
        const nodes: SavedNode[] = JSON.parse(script!.textContent!).props
            .automation.workflow.nodes;

        return nodes.find((node) => node.type === 'action')!;
    });
}

const actionNode = (page: Page) => page.locator('.vue-flow__node-action');

test.describe('visual automation send email step', () => {
    test('the "Add next step" dialog offers the send email step', async ({
        page,
    }) => {
        await page.goto('/visual-automations/create');
        await page.getByRole('button', { name: 'Add step' }).first().click();

        await expect(
            page.getByRole('button', { name: /Send email/ }),
        ).toBeVisible();
    });

    test('a user writes the email of the step, saves it and cannot go live with no sender', async ({
        page,
    }) => {
        await page.goto('/visual-automations/create');
        await page.getByLabel('Automation name').fill(unique('e2e-send-email'));
        await actionNode(page)
            .getByLabel('Do')
            .selectOption({ label: 'Send email' });

        await expect(
            actionNode(page).getByText('Save the automation, then write'),
        ).toBeVisible();

        await page.getByRole('button', { name: 'Save automation' }).click();
        await expect(page).toHaveURL(/\/visual-automations\/\d+$/);

        await actionNode(page)
            .getByRole('button', { name: 'Write email' })
            .click();

        const dialog = page.getByRole('dialog');
        await expect(dialog.getByText('Email of this step')).toBeVisible();
        await dialog.getByLabel('Subject').fill('Welcome to the club');
        await dialog.locator('.ProseMirror').click();
        await page.keyboard.type('Hello and welcome.');
        await dialog.getByRole('button', { name: 'Save email' }).click();

        await expect(dialog).toBeHidden();
        await expect(
            actionNode(page).getByText('Welcome to the club'),
        ).toBeVisible();
        await expect(
            actionNode(page).getByText(
                'Select a verified sender for the email of this step.',
            ),
        ).toBeVisible();

        await page.getByRole('button', { name: 'Save automation' }).click();
        await expect(page.getByText('Automation saved.')).toBeVisible();
        await page.reload();

        const data = (await savedAction(page)).data ?? {};
        expect(data.action_type).toBe('send_email');
        expect(typeof data.value).toBe('number');
        await expect(
            actionNode(page).getByRole('button', { name: 'Edit email' }),
        ).toBeVisible();

        await page.getByRole('switch', { name: 'Live' }).click();
        await page.getByRole('button', { name: 'Go live' }).click();

        await expect(
            page
                .getByText('Select a verified sender for the email of this step.')
                .last(),
        ).toBeVisible();
        await expect(page.getByText('Draft', { exact: true })).toBeVisible();
    });
});
