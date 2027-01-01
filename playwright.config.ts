import { tmpdir } from 'node:os';
import { join } from 'node:path';

import { defineConfig, devices } from '@playwright/test';

// The end-to-end tests run against `php artisan serve` with .env.e2e.
// tests/e2e/prepare-env.mjs writes that file. The tests use the built Vite
// assets, so run `npm run build` first. CONTRIBUTING.md has the steps.
const port = process.env.E2E_PORT ?? '8123';
const baseURL = `http://127.0.0.1:${port}`;

// The setup page closes when a user exists. This second server has a database
// with no user, for the accessibility test of the setup page.
const setupPort = (process.env.E2E_SETUP_PORT ??= String(Number(port) + 1));

const php = process.env.E2E_PHP ?? 'php';

// Set E2E_BROWSER_CHANNEL=chrome to use the installed Google Chrome instead
// of the Chromium that `npx playwright install chromium` downloads.
const channel = process.env.E2E_BROWSER_CHANNEL || undefined;

const server = {
    reuseExistingServer: false,
    timeout: 180_000,
    stdout: 'ignore',
    stderr: 'pipe',
    // "artisan serve" runs the PHP workers in their own process group and
    // stops that group when it gets SIGTERM. The default SIGKILL leaves the
    // workers alive, and the teardown then waits until the job times out.
    gracefulShutdown: { signal: 'SIGTERM', timeout: 15_000 },
} as const;

export default defineConfig({
    testDir: './tests/e2e',
    fullyParallel: false,
    workers: 1,
    forbidOnly: !!process.env.CI,
    retries: process.env.CI ? 1 : 0,
    reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
    timeout: 30_000,
    expect: { timeout: 10_000 },
    use: {
        baseURL,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        {
            name: 'setup',
            testMatch: /auth\.setup\.ts/,
            use: { ...devices['Desktop Chrome'], channel },
        },
        {
            name: 'chromium',
            testIgnore: /auth\.setup\.ts/,
            dependencies: ['setup'],
            use: { ...devices['Desktop Chrome'], channel },
        },
    ],
    webServer: [
        {
            command: [
                'node tests/e2e/prepare-env.mjs',
                `${php} artisan migrate:fresh --env=e2e --force --no-interaction --seed --seeder="Database\\Seeders\\E2eSeeder"`,
                `${php} artisan serve --env=e2e --host=127.0.0.1 --port=${port} --no-reload`,
            ].join(' && '),
            url: `${baseURL}/up`,
            env: { APP_ENV: 'e2e', E2E_PORT: port },
            ...server,
        },
        {
            // Playwright starts this server after the first server, which
            // writes .env.e2e. No test writes to this database.
            command: [
                `${php} artisan migrate --env=e2e --force --no-interaction`,
                `${php} artisan serve --env=e2e --host=127.0.0.1 --port=${setupPort} --no-reload`,
            ].join(' && '),
            url: `http://127.0.0.1:${setupPort}/up`,
            env: {
                APP_ENV: 'e2e',
                APP_URL: `http://127.0.0.1:${setupPort}`,
                DB_DATABASE: join(
                    tmpdir(),
                    `byomailer-e2e-setup-${setupPort}.sqlite`,
                ),
            },
            ...server,
        },
    ],
});
