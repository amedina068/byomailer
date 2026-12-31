import { createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';

import { expect, test, type Page } from '@playwright/test';

import { expectAccessible } from './accessibility';
import { ownerStorageState } from './support';

const publicPages = {
    login: '/login',
    'forgot password': '/forgot-password',
    'reset password': '/reset-password/token?email=owner@example.com',
    guide: '/documentation/guides/getting-started',
    'policies guide': '/documentation/guides/create-policies',
    'MCP guide': '/documentation/guides/mcp-server',
    'API introduction': '/documentation/api',
    'API contacts': '/documentation/api/contacts',
    'API newsletters': '/documentation/api/newsletters',
};

// E2eSeeder makes the records of these addresses.
const dashboardPages = {
    dashboard: '/dashboard',
    reputation: '/reputation',
    lists: '/lists',
    'new list': '/lists/create',
    list: '/lists/1',
    'list form': '/lists/1/edit',
    segments: '/segments',
    'new segment': '/segments/create',
    segment: '/segments/1',
    'segment form': '/segments/1/edit',
    contacts: '/contacts',
    'new contact': '/contacts/create',
    'contact import': '/contacts/import',
    contact: '/contacts/1',
    'contact mail': '/contact-mails/1',
    attributes: '/attributes',
    tags: '/tags',
    projects: '/projects',
    templates: '/email-templates',
    'new template': '/email-templates/create',
    'template form': '/email-templates/2/edit',
    blocks: '/blocks',
    'new block': '/blocks/create',
    'block form': '/blocks/1/edit',
    'email logs': '/email-logs',
    'email log': '/email-logs/1',
    newsletters: '/newsletters',
    'sent newsletter': '/newsletters/1',
    'newsletter content': '/newsletters/2/content',
    'newsletter variables': '/newsletters/2/variables',
    'newsletter filters': '/newsletters/2/filters',
    'newsletter preview': '/newsletters/2/preview',
    'newsletter schedule': '/newsletters/2/schedule',
    automations: '/automations',
    'new automation': '/automations/create',
    'automation form': '/automations/1/edit',
    'visual automations': '/visual-automations',
    'new visual automation': '/visual-automations/create',
    sequences: '/sequences',
    'new sequence': '/sequences/create',
    sequence: '/sequences/1',
    'sequence step': '/sequences/1/steps/1',
    'sequence contacts': '/sequences/1/contacts',
    'profile settings': '/settings/profile',
    'password settings': '/settings/password',
    'appearance settings': '/settings/appearance',
    'email identities': '/settings/identities',
    'email identity': '/settings/identities/1',
    'AWS credentials': '/settings/email-credentials',
    'storage settings': '/settings/storage',
    'API tokens': '/settings/api-tokens',
    webhooks: '/settings/webhooks',
    webhook: '/settings/webhooks/1',
    'team settings': '/settings/team',
    'AWS onboarding': '/onboarding/aws',
    users: '/admin/users',
    'instance settings': '/admin/settings',
};

// Opens a page and makes sure that it is the page, not an error or a redirect.
async function open(page: Page, url: string): Promise<void> {
    const response = await page.goto(url);

    expect(response?.status()).toBe(200);
    expect(new URL(page.url()).pathname).toBe(
        new URL(url, page.url()).pathname,
    );
    await page.waitForLoadState('networkidle');
}

// The same token as App\Support\InstanceSetup. It comes from the APP_KEY.
function setupToken(): string {
    const appKey = readFileSync('.env.e2e', 'utf8').match(
        /^APP_KEY=(\S+)$/m,
    )?.[1];

    return createHmac('sha256', appKey ?? '')
        .update('byomailer-setup')
        .digest('hex')
        .slice(0, 32);
}

test.describe.configure({ timeout: 90_000 });

test.describe('public pages', () => {
    for (const [name, url] of Object.entries(publicPages)) {
        test(name, async ({ page }) => {
            await open(page, url);
            await expectAccessible(page);
        });
    }

    test('documentation menu on a phone', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await open(page, '/documentation/api/contacts');
        await page.getByRole('button', { name: 'Documentation menu' }).click();
        await expectAccessible(page);
    });
});

test.describe('setup', () => {
    const setup = `http://127.0.0.1:${process.env.E2E_SETUP_PORT}/setup`;

    test('without the token', async ({ page }) => {
        await open(page, `${setup}?token=wrong`);
        await expect(page.getByRole('alert')).toBeVisible();
        await expectAccessible(page);
    });

    test('with the token', async ({ page }) => {
        await open(page, `${setup}?token=${setupToken()}`);
        await expect(
            page.getByRole('button', { name: 'Create the owner account' }),
        ).toBeVisible();
        await expectAccessible(page);
    });
});

test.describe('dashboard', () => {
    test.use({ storageState: ownerStorageState });

    for (const [name, url] of Object.entries(dashboardPages)) {
        test(name, async ({ page }) => {
            await open(page, url);
            await expectAccessible(page);
        });
    }

    test('project dialog', async ({ page }) => {
        await open(page, '/projects');
        await page.getByRole('button', { name: 'New project' }).click();
        await expect(page.getByRole('dialog')).toBeVisible();
        await expectAccessible(page);
    });

    test('setup guide', async ({ page }) => {
        await open(page, '/dashboard');
        await page.getByRole('button', { name: /setup guide/i }).click();
        await expect(page.locator('#onboarding-checklist-panel')).toBeVisible();
        await expectAccessible(page);
    });
});
