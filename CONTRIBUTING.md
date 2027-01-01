# Contributing to BYOMailer

This guide tells you how to run BYOMailer on your computer, how to test a change, and which rules the code follows.

## Stack

- PHP 8.4 and Laravel 13
- Inertia 3, Vue 3.5, Tailwind CSS 4, and Vite 7
- Laravel Fortify for authentication, Sanctum for API tokens, Horizon for queues, and Laravel MCP for the MCP server
- PHPUnit 12 for the PHP tests and Vitest 4 for the JavaScript tests
- SQLite by default, and MySQL 8.4 with Redis and Horizon as an option. The tests and local development use SQLite.

## Local setup

1. Install PHP 8.4 with the `bcmath`, `exif`, `gd`, `intl`, `pdo_sqlite`, and `redis` extensions.
2. Install Composer and Node 24. The `.nvmrc` file names the Node version.
3. Install the dependencies, create `.env`, generate the key, run the migrations, and build the frontend:

   ```bash
   composer setup
   ```

   `.env.example` is for a real install, so it sets `APP_ENV=production` and `APP_DEBUG=false`. For development on your computer, set `APP_ENV=local` and `APP_DEBUG=true` in `.env`.

4. Create the owner account in the terminal:

   ```bash
   php artisan byomailer:install
   ```

   To use the setup page instead, open the app and enter the setup token. Run `php artisan byomailer:setup-url` to get the URL with the token.

5. Start the app server, the queue worker, the log viewer, and Vite:

   ```bash
   composer dev
   ```

> Note: PHP 8.5 does not work yet. One dependency (`phpoffice/phpspreadsheet`) does not accept it.

## Tests

Run the PHP tests. `--parallel` runs them in one process for each CPU core:

```bash
php artisan test --compact --parallel
```

Run one file or one test:

```bash
php artisan test --compact tests/Feature/InstallCommandTest.php
php artisan test --compact --filter=test_it_refuses_to_run_when_a_user_already_exists
```

Run the JavaScript tests:

```bash
npm test
```

The Vue code imports route helpers that Wayfinder generates. If Vitest cannot find `@/routes` or `@/actions`, run `php artisan wayfinder:generate --with-form` first.

The test base class calls `Http::preventStrayRequests()`. A test must fake each HTTP call. A test must not call AWS. Mock the SES, SNS, and SQS services the way the existing tests do. `phpunit.xml` sends each AWS SDK call to a closed local port, so a call that a test does not mock fails at once.

### End-to-end tests

The Playwright tests in `tests/e2e/` open the app in Chromium. They test the login, the public pages, contacts, and tags.

Run them from a checkout that has the Composer and npm dependencies:

```bash
npx playwright install chromium
npm run build
npm run test:e2e
```

`npm run test:e2e` starts the app itself. It does these steps:

1. `tests/e2e/prepare-env.mjs` writes `.env.e2e` from `.env.example`. The file sets a new SQLite file in the temporary folder, the `array` mailer, the `sync` queue, and an AWS endpoint on a closed local port.
2. `php artisan migrate:fresh --env=e2e --seed --seeder="Database\Seeders\E2eSeeder"` makes a known state. The seeder makes the owner `e2e@example.com` with the password `password`, one tag, and one contact.
3. `php artisan serve --env=e2e` serves the app on port 8123.

The tests use the built Vite assets. After you change the frontend, run `npm run build` again.

The tests need no `.env` file and no secret. The script keeps the `APP_KEY` of an earlier `.env.e2e`. If the file has no key, the script generates a new key. `.gitignore` excludes `.env.e2e`.

You can change the defaults with these variables:

- `E2E_PORT`: the port of the app. The default is `8123`.
- `E2E_SETUP_PORT`: the port of the second server, for the setup page. The default is the next port after `E2E_PORT`.
- `E2E_PHP`: the PHP binary. The default is `php`.
- `E2E_DATABASE`: the path of the SQLite file.
- `E2E_BROWSER_CHANNEL`: set it to `chrome` to use the installed Google Chrome instead of the Chromium of Playwright.

The `End-to-end tests` job in `.github/workflows/ci.yml` runs these steps from a clean checkout, with PHP 8.4 and Node 24:

```bash
composer install --no-interaction --no-progress --prefer-dist
npm ci
npx playwright install --with-deps chromium
npm run build
CI=true npm run test:e2e
```

If a test fails, Playwright writes a trace to `test-results/`. With `CI` set, it also writes an HTML report to `playwright-report/`. When the CI job fails, it uploads the two folders as the `playwright-report` artifact.

`tests/e2e/accessibility.spec.ts` runs [axe](https://github.com/dequelabs/axe-core) on the public pages, the login, the setup page and the dashboard. It scans each page at desktop width with a light and with a dark operating system, and at phone width. A new fault fails the test. If you add a page, add its address to that file. Do not switch off a rule. If a fault must stay, name it in `KnownFault` with its reason.

The setup page closes when a user exists. For this reason, Playwright starts a second server with an empty database for the scan of the setup page. The tests do not create the owner there. The tests do not cover the sign-up page, because registration is off by default.

## Code style and checks

Format the PHP code with Pint before you commit. Pint also replaces an inline fully-qualified class name with a `use` import:

```bash
vendor/bin/pint --dirty
```

Run the static analysis (Larastan, level 6). `phpstan-baseline.neon` holds the old errors, so only a new error fails. Do not add an entry to the baseline. Correct the code:

```bash
composer analyse
```

`tests/Feature/ConventionsTest.php` checks the project rules in the source: no untyped `$...Id` controller parameters, no `app()` or `resolve()` in `app/`, no `$fillable`, no `declare(strict_types=1)`, short methods, and short Vue files. Each check has an allowlist of old violations. The allowlist can only become shorter. When you correct an old violation, remove its entry.

Check the frontend types, and lint and format check the frontend files that your branch changes:

```bash
php artisan wayfinder:generate --with-form
npm run types
npm run lint:changed
```

CI runs Pint, Larastan, the PHP tests, the type check, ESLint and Prettier on the changed files, the JavaScript tests, a production build, the API documentation check, and the end-to-end tests on each pull request.

CI also runs `composer audit --locked`. The audit reads `composer.lock` and reports the packages that have security advisories. If a package has a known advisory, the audit fails the run. Update the package before you merge. Run the same check on your computer:

```bash
composer audit --locked
```

If you change the `Dockerfile` or a file in `deploy/docker/`, build the image and run `bash tests/docker/image-test.sh byomailer:test 1.2.3`. The test starts the image on an empty volume, and then runs the status and doctor commands. It needs Docker and `jq`. CI runs it on each pull request. To test the upgrade from the last release, run `bash tests/docker/upgrade-test.sh byomailer:test 1.2.3`.

A new push to a pull request cancels the CI run of the old commit. Each push to `main` runs to the end.

If you change `install.sh`, run `shellcheck install.sh` and `bash tests/install/installer-test.sh`. The tests use stub commands, so they need no Docker. The installer keeps all its code in functions, and its last line calls `main`. A partial download then runs nothing. Before you open the pull request, run the installer with `--dry-run`.

If you change the install steps or a `byomailer:` command, also change `README.md` and `INSTALL.md`. `INSTALL.md` gives the steps to an AI agent, so each command and each JSON field in it must be correct.

## Rules for PHP code

- Do not add `declare(strict_types=1);`.
- Import each class with `use` at the top of the file. Do not write an inline fully-qualified name, also not in docblocks and tests.
- Models use `protected $guarded = [];`. Validate input in a FormRequest.
- Give each method a return type and a type for each parameter.
- Put logic that talks to an external API in a service under `app/Services/`, not in a model.
- Give a non-CRUD action its own invokable controller. One controller method returns one type of response.
- Do not write SQL for one database engine. Production runs MySQL and the tests run SQLite. Build JSON expressions through the query grammar.
- Do not depend on JSON key order or on row order without `orderBy()`. MySQL reorders JSON object keys and returns rows in index order. SQLite keeps insertion order.

## Multi-tenancy

A `Client` has many users. Each resource model uses the `BelongsToClient` trait, which adds `ClientScope`.

- `ClientScope` filters by the current tenant, `Tenant::id()`. A request gets the tenant from the logged-in user, and each job that the request dispatches gets the same tenant.
- With no tenant, a query on a client model throws `MissingTenantException` in tests and local. In production, it matches no rows.
- In a command, a cron job, or a webhook, run the work of one client inside `Tenant::run($clientId, ...)`. For a scan of all clients, use `withoutGlobalScopes()` and filter by `client_id` yourself.
- The unsubscribe, preference, and opt-in pages have no logged-in user. The mail in the link gives the tenant. Make sure that the contact belongs to the same client as the email before you change data.

`SendPermissionAlertCommand`, `ProcessSesEventJob`, and `SendNewsletterChunkJob` show the correct pattern for background work.

## Email rules

- Send each campaign email through `UserMailerFactory::mailerFor($user)`, so it uses the SES credentials of the account. Do not use `Mail::to()` for campaign email.
- Gate each new send path with `EmailSendingGate::evaluate()`. Check the content with `SendableContentCheck::problems()` before a newsletter or a sequence step goes live. That check blocks a blank subject or a blank body.
- Show the result of `SendableContentCheck::warnings()` to the user. It reports content without `{{ unsubscribe_url }}` and accounts without a postal address. These are the responsibility of the sender, so they never block a send.
- Pass the HTML of each send path through `EmailHtmlCleaner::clean()`. It removes the slot marker and the styles that repeat the base style of `emails.newsletter`. Make the plain text part with `HtmlToText::convert()`.
- If you add a route that a contact opens from an email, add its path to `RestrictHostToLinkRoutes::ALLOWED_PATHS`. Build its URL through `ContactMail::linkDomainHost()`, so it works on custom link domains.
- Content uses Liquid. `App\Support\Liquid` renders it in a sandbox: no file system, no PHP objects, a time limit, an output limit and a loop limit. Each `{{ }}` output in HTML is escaped. Content with only `{{ variable }}` placeholders is plain. The old replacement (`ReplacesTemplateVariables`) still renders plain content and content that is not valid Liquid, so their output does not change. `tests/Feature/LegacyContentRenderTest.php` locks that output.
- Render a message only through `Message::render()`. It picks Liquid or the old replacement, and it checks the rendered HTML of Liquid content for unsafe HTML. The mailable adds `unsubscribe_url` and `opt_in_url` when it renders the email.
- Never call `Liquid::render()`, `ContentConditions::compile()` or the `ContentConditionEvaluator` outside `Message`. The one other caller of `ContentConditionEvaluator::forContacts()` is `SendNewsletterChunkJob`.
- Call `Liquid::error()`, `Liquid::strip()` and `ContentConditions::parse()` only in `Message` and in the rules in `app/Rules`, for example `ValidLiquid` and `SafeHtml`.
- Any file can call `Liquid::isPlain()` and `Liquid::contactVariables()`, because they only read the content. `DetectsTemplateVariables` uses them. `tests/Feature/ConventionsTest.php` fails on each other new caller.
- Add the `ValidLiquid` rule to each new field that saves a subject, a preview text or a body.
- `DetectsTemplateVariables` and `Message::templateFields()` list the variables that the content reads. For Liquid content, both read `Liquid::contactVariables()`, so they do not list loop variables, assigned variables or `bm_condition` variables.
- A conditional section is a `<div data-bm-condition="…">` element in an HTML body. Its value is a JSON list of audience filters with the categories `attributes`, `tags`, `lists` and `topics`, or a segment condition `{"segment_id": n}`. Newsletters, sequence steps and opt-in emails can have sections. `ValidContentConditions` refuses them in blocks and email templates.
- `ValidContentConditions` enforces the caps of one body: 10 distinct conditions, a depth of 3, 10 filters for each condition, 100 values for each filter, 4096 bytes for each value and 200 references. Each tag, list, topic and segment must be in the client. Tag names match without regard to case.
- `ContentConditions::compile()` changes each section into `{% if bm_condition.c_<key> %}…{% endif %}`. The key is the SHA-256 hash of the canonical JSON. A section has no else branch. A message with a section always renders with Liquid and sends one email to each contact. The SES bulk path throws an exception for it.
- `ContentConditionEvaluator::forContacts()` runs one contacts query for each distinct condition, for all the contacts of a chunk. A chunk with K conditions runs K queries, and K is 10 or less. A message with no section runs no query.
- The evaluator fails closed. A missing or foreign segment, a missing value in mode `all` or `none`, a filter with no usable value, or a query error hides the section. Mode `any` ignores a missing value. The send continues.
- A stored audience filter that cannot be read in full matches no contact. Send and count paths use `audienceFilters()`. `effectiveFilters()` is for display only.
- Each send path stores the result in `contact_mails.template_data.bm_condition`. `ContactMailExport` reads this stored map and evaluates nothing. In the export, a row with no map shows each section as hidden. Contact data keys that start with `bm_condition` never reach the map.
- The contact history page shows the stored message HTML with every section, and the stored map next to it. It hides no section and evaluates nothing.
- `ContactMailResource` and the MCP tool `ContactMailDetailsTool` return the stored map in `template_data.bm_condition`.

## Upgrade notes

### Liquid content and conditional sections

The commands of these steps ship with this release. This release changes who an old stored filter reaches as soon as a send or the sequence cron runs, so do the checks before the workers start.

1. Deploy this release.
2. Do not start the queue workers and the scheduler yet.
3. Run `php artisan audience-filters:check` in your app container. In a Compose install, run `docker compose exec web php artisan audience-filters:check`.
4. Run `php artisan messages:liquid-check` in the same container.
5. Fix each listed record. For an audience line, open the segment, sequence or newsletter and fix the filter. For a message line, do what the line says.
6. Start the queue workers and the scheduler.

If you run the one-container image, the queue worker and the scheduler start with the container. Run the audience check first in a one-off container of the new image, before you replace the running container. Give it the same `/data` volume and the same `-e` options as the running container. Skip the image entrypoint, so that no worker, scheduler or migration starts:

```bash
docker pull ghcr.io/amedina068/byomailer
docker run --rm --entrypoint php -v byomailer:/data ghcr.io/amedina068/byomailer /var/www/html/artisan audience-filters:check
```

Fix each listed record. Then replace the running container as the Upgrade section of the README shows. Run `messages:liquid-check` in the new container after it starts, because the command reads a mark that the migration writes. An old email sends the same as before, so this check can wait.

The two commands change nothing. There is no new setting.

An email that is stored before the update sends the same as before. Before this release, `{% if %}` and `{{ name | upcase }}` were only text. The migration marks each stored message that has such text in `messages.legacy_placeholders`, and the message keeps the old replacement. Liquid starts for the message when an author changes its content.

A stored audience filter that BYOMailer cannot read in full now reaches nobody, not every contact. This applies to empty or unusable values, a broken date, and a missing or foreign segment. A newsletter send with a missing or foreign segment stops and is marked failed. Other such filters reach no contact. A live sequence with such a filter exits its contacts.

New saves already refuse these filters, so only old stored data changes. Steps 3 and 5 find and fix this data.

#### Rollback

Do this step before you roll back to a release without Liquid and sections. Pause or unschedule each newsletter and sequence that uses sections or Liquid. The older release shows each section to each contact. A pending mail with stored section results also fails to send on the older release.

If you also roll back the migrations and update again later, the migration marks the messages a second time. An email with Liquid from the first update then sends its code as text. Open each such email, change its content and save it.

## API changes

The OpenAPI document that Scramble generates is the API contract. `docs/api/` has the committed copy:

- `openapi.yaml`: the OpenAPI 3.1 document
- `postman_collection.json`: the Postman collection, with one folder for each tag
- `postman_environment.json`: the Postman environment, with the `baseUrl` and `token` variables

`public/docs/openapi.json` has the same document as JSON. The documentation pages serve it.

When you add or change an endpoint:

1. Give the controller method a docblock. The first line is the summary. The next paragraph is the description.
2. Put a `#[Group]` attribute on a new controller. Use one of the existing tag names, or add a new tag with a description and a weight.
3. If the method reads a query parameter without `$request->validate()`, add a `#[QueryParameter]` attribute.
4. Run `php artisan scramble:analyze`. It must report no errors.
5. Make the OpenAPI document and the Postman files again, and commit the changes in `docs/api/` and `public/docs/openapi.json`:

   ```bash
   composer api-docs
   ```

   The script runs `php artisan byomailer:openapi` and then `php artisan byomailer:postman`. The second command runs the pinned `openapi-to-postmanv2` with `npx`, so it needs Node and a network connection the first time. Scramble reads the column types from the database, so run the migrations first.

6. Update the Postman collection of the dashboard in `app/Http/Controllers/DocumentationPostmanController.php`.
7. Add request and response examples to `public/docs/api-documentation.md`.
8. For a new resource, add a `documentation.api.<resource>` route in `routes/web.php`, a method in `DocumentationApiController`, a page in `resources/js/pages/documentation/api/`, and an entry in `resources/js/composables/useDocumentationSidebar.ts`.

CI runs `composer api-docs` and fails when `docs/api/` or `public/docs/openapi.json` changes.

`public/docs/` uses `https://byomailer.example` as the example host. The app replaces it with `APP_URL` when it serves the files. The Postman files use `https://app.example.com` and `YOUR_API_TOKEN` as placeholder values.

## Frontend rules

- Use Node 24. Vite 7 and Vitest 4 fail on older versions.
- Read `DESIGN_SYSTEM.md` for the short version of the design rules. Follow `STYLE_GUIDE.md`: Phosphor icons in the regular weight, the `bm-*` CSS variables, a maximum radius of 6px, and JetBrains Mono for numbers.
- `npm run build` does not check types. Run `npm run types` and `npm run lint:changed`.
- When a deferred prop loads on a page, show a skeleton until it arrives.

## Release notes

If a pull request has a change that users can see, add a `## Release note` section to its body. Write one or two short sentences in plain text, not Markdown or HTML. Tell the user what changed.

The release notes are in `getting-started/release-notes.md` of the [docs repository](https://github.com/amedina068/byomailer-docs). When a release goes out, the maintainer copies the notes of the merged pull requests to that page. Do not add a release notes file to this repository.

## Changelog

If a pull request changes the behavior for users, add one fragment file to [changelog.d/](changelog.d/README.md). Do not edit [CHANGELOG.md](CHANGELOG.md) in the pull request. Each fragment is a new file, so two pull requests cannot have a merge conflict in the changelog.

The file name is `<name>.<section>.md`. The section is one of the Keep a Changelog sections: `added`, `changed`, `deprecated`, `removed`, `fixed`, or `security`. For example, `changelog.d/newsletter-send-claim.fixed.md` contains one list item:

```markdown
- A newsletter starts one send only.
```

At release time, `scripts/changelog-release.sh` moves the fragments into `CHANGELOG.md`.

## Pull requests

1. Read the [code of conduct](CODE_OF_CONDUCT.md). It applies to issues, pull requests, and reviews.
2. To report a bug or to ask for a feature, open an issue with the matching template. If the change is large, open an issue first.
3. Make a branch from `main`.
4. Write or update a test for each change.
5. Run Pint and the tests for the code that you changed.
6. Open a pull request. Fill in the pull request template. Tell what changed and why.

## Pull request titles

The title of each pull request must follow [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/). The `PR title` check fails when the title does not follow the format. Examples:

- `feat: add a CSV export of the sequence stats`
- `fix(newsletters): start one send only`
- `docs: explain the SES event queue`

Use one of these types: `feat`, `fix`, `docs`, `style`, `refactor`, `perf`, `test`, `build`, `ci`, `chore` or `revert`. The scope in parentheses is optional.

GitHub makes the release notes from the titles of the merged pull requests. Write each title for a person who reads the release notes.

## Triage

Each issue form adds a type label and the `needs-triage` label to a new issue. The maintainer reads each new issue, removes `needs-triage` and sets the correct type label: `bug`, `enhancement`, `documentation` or `question`.

## Security

Do not open a public issue for a security problem. Report it in private through a GitHub security advisory. [SECURITY.md](SECURITY.md) gives the steps.
