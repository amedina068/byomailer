import { expect, type Page, test } from '@playwright/test';

import { ownerStorageState, unique } from './support';

test.use({ storageState: ownerStorageState });

interface Workflow {
    nodes: Array<{ id: string; type: string; data?: Record<string, unknown> }>;
    edges: Array<{ source: string; target: string; sourceHandle?: string }>;
}

// The props of the page that the server sent on the last full load.
async function savedWorkflow(page: Page): Promise<Workflow> {
    return page.evaluate(() => {
        const script = document.querySelector('script[data-page]');
        return JSON.parse(script!.textContent!).props.automation.workflow;
    });
}

const stepNode = (page: Page, type: string) =>
    page.locator(`.vue-flow__node-${type}`);

async function createAutomation(page: Page, name: string): Promise<void> {
    await page.goto('/visual-automations/create');
    await page.getByLabel('Automation name').fill(name);
}

async function addStep(page: Page, button: string, type: RegExp) {
    await page.getByRole('button', { name: button }).first().click();
    await page.getByRole('dialog').getByRole('button', { name: type }).click();
}

async function save(page: Page): Promise<void> {
    await page.getByRole('button', { name: 'Save automation' }).click();
}

test.describe('visual automations', () => {
    test('a condition inserted on an edge keeps the next step on its yes branch', async ({
        page,
    }) => {
        await createAutomation(page, unique('e2e-insert-condition'));

        // The default workflow is trigger → action. Insert on that edge.
        await addStep(page, 'Insert step', /^Condition/);
        await expect(stepNode(page, 'condition')).toHaveCount(1);

        await save(page);
        await expect(page).toHaveURL(/\/visual-automations\/\d+$/);
        await expect(page.getByText('Automation created.')).toBeVisible();

        await page.reload();

        const workflow = await savedWorkflow(page);
        const condition = workflow.nodes.find((n) => n.type === 'condition')!;
        const action = workflow.nodes.find((n) => n.type === 'action')!;

        expect(workflow.edges.filter((e) => e.source === condition.id)).toEqual(
            [
                expect.objectContaining({
                    target: action.id,
                    sourceHandle: 'yes',
                }),
            ],
        );

        // The action is drawn under the condition, not on top of the trigger.
        // The canvas moves while it fits the workflow, so one read of the
        // boxes can mix two positions.
        await expect(async () => {
            const trigger = await stepNode(page, 'trigger').boundingBox();
            const conditionBox = await stepNode(
                page,
                'condition',
            ).boundingBox();
            const actionBox = await stepNode(page, 'action').boundingBox();
            expect(conditionBox!.y).toBeGreaterThan(
                trigger!.y + trigger!.height,
            );
            expect(actionBox!.y).toBeGreaterThan(
                conditionBox!.y + conditionBox!.height,
            );
        }).toPass({ timeout: 10_000 });

        // The empty "No" branch offers a new step.
        await expect(
            page.getByRole('button', { name: 'Add step to the No branch' }),
        ).toBeVisible();
    });

    test('a server error shows inside the step that caused it', async ({
        page,
    }) => {
        await createAutomation(page, unique('e2e-server-error'));
        await addStep(page, 'Add step', /^Delay/);
        await save(page);
        await expect(page).toHaveURL(/\/visual-automations\/\d+$/);

        // The browser accepts only whole numbers, so change the request on
        // its way to the server.
        await page.route(/\/visual-automations\/\d+$/, async (route) => {
            const request = route.request();

            if (request.method() !== 'PUT') {
                return route.continue();
            }

            const body = JSON.parse(request.postData()!);
            const delay = body.workflow.nodes.findIndex(
                (n: { type: string }) => n.type === 'delay',
            );
            body.workflow.nodes[delay].data.duration = 1.5;

            await route.continue({ postData: JSON.stringify(body) });
        });

        await page.getByLabel('Automation name').fill(unique('e2e-renamed'));
        await save(page);

        await expect(
            stepNode(page, 'delay').locator('[data-has-errors="true"]'),
        ).toBeVisible();
        await expect(stepNode(page, 'delay').getByRole('alert')).toContainText(
            'duration',
        );
        await expect(page.locator('[data-has-errors="true"]')).toHaveCount(1);
        await expect(page.getByText('1 step has an error')).toBeVisible();
    });
});
