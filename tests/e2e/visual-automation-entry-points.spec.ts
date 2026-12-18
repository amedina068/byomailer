import { expect, type Page, test } from '@playwright/test';

import { ownerStorageState, unique } from './support';

test.use({ storageState: ownerStorageState });

interface Workflow {
    nodes: Array<{ id: string; type: string; data?: Record<string, unknown> }>;
    edges: Array<{ source: string; target: string }>;
}

// The props of the page that the server sent on the last full load.
async function savedWorkflow(page: Page): Promise<Workflow> {
    return page.evaluate(() => {
        const script = document.querySelector('script[data-page]');
        return JSON.parse(script!.textContent!).props.automation.workflow;
    });
}

const triggers = (page: Page) => page.locator('.vue-flow__node-trigger');

test.describe('visual automation entry points', () => {
    test('a second trigger starts its own path next to the first one', async ({
        page,
    }) => {
        await page.goto('/visual-automations/create');
        await page.getByLabel('Automation name').fill(unique('e2e-entry'));

        await page.getByRole('button', { name: 'Add entry point' }).click();
        await expect(triggers(page)).toHaveCount(2);

        await triggers(page)
            .nth(1)
            .getByLabel('When')
            .selectOption({ label: 'API call' });
        await expect(triggers(page).nth(1)).toContainText(
            'Save the automation to see the URL.',
        );

        // The new trigger is the last node, so its "Add step" button is last.
        await page
            .getByRole('button', { name: 'Add step', exact: true })
            .last()
            .click();
        await page
            .getByRole('dialog')
            .getByRole('button', { name: /^Action/ })
            .click();

        await triggers(page)
            .first()
            .getByLabel('When')
            .selectOption({ label: 'Custom attribute changed' });
        await expect(
            triggers(page).first().getByLabel('Attribute'),
        ).toHaveValue('');

        await page.getByRole('button', { name: 'Save automation' }).click();
        await expect(page).toHaveURL(/\/visual-automations\/(\d+)$/);
        await page.reload();

        const workflow = await savedWorkflow(page);
        const saved = workflow.nodes.filter((n) => n.type === 'trigger');
        expect(saved.map((n) => n.data?.trigger_type)).toEqual([
            'attribute_changed',
            'api',
        ]);
        for (const trigger of saved) {
            expect(workflow.edges.some((e) => e.source === trigger.id)).toBe(
                true,
            );
        }

        const id = page.url().match(/(\d+)$/)![1];
        await expect(triggers(page).nth(1)).toContainText(
            `/api/v1/visual-automations/${id}/trigger`,
        );

        // The two entry points stand side by side on the first row and do
        // not overlap. The canvas zooms to fit, so compare the boxes only.
        const first = (await triggers(page).first().boundingBox())!;
        const second = (await triggers(page).nth(1).boundingBox())!;
        expect(second.y).toBeLessThan(first.y + first.height / 2);
        expect(first.y).toBeLessThan(second.y + second.height / 2);
        expect(second.x).toBeGreaterThan(first.x + first.width);
    });
});
