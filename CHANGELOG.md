# Changelog

All notable changes to this project are in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

This file lists the changes to the code for each release. The release notes for users are on the [release notes page](https://byomailer.com/docs/getting-started/release-notes) of the docs.

## [Unreleased]

## [0.5.0] - 2027-01-01

This version adds conditional sections and Liquid code to emails. The emails that you have now send the same as before.

**An old audience filter that BYOMailer cannot read now reaches nobody.** Before, it reached every contact. Look for these filters before the first send:

1. Make a backup.
2. Run `php artisan audience-filters:check` with the new version, before the queue workers and the scheduler start. The [upgrade notes](https://github.com/amedina068/byomailer/blob/main/CONTRIBUTING.md#upgrade-notes) have the commands for Docker.
3. Fix each segment, sequence or newsletter in the list.
4. Start the queue workers and the scheduler.

Before you go back to an older version, pause each newsletter and sequence that uses a section or Liquid code. The older version shows each section to each contact.

Known limit: in an email with a section or Liquid code, a contact value that looks like code, for example `Data: Analytics`, makes the email of that contact fail. The report shows the failure.

### Added

- In the email editor, "Show only to…" puts the selected blocks in a section that only the contacts with the chosen attributes, tags, lists, topics or segment see. API and MCP authors write the same `<div data-bm-condition>` section, and a missing segment, or a missing value in mode all or none, hides the section.
- Newsletters, sequence steps and opt-in emails can use Liquid conditions, loops and filters, and an email with Liquid sends one message to each contact. An email that you stored before the update sends the same as before, also when its text has `{% %}` or `{{ name | filter }}`. Liquid starts for that email after you change its content. To see these emails, run `php artisan messages:liquid-check`.
- You can hide the setup guide with the new "Hide guide" button in the guide. BYOMailer keeps this choice for your user only, so it stays after a reload, in another browser and after you log in again. To open the guide again, select "Show setup guide" in the menu under your name.

### Changed

- "New newsletter" opens an empty editor and adds no draft to the newsletters list. The draft exists after the first save of the content step. Until then, the other steps stay closed. The page `/newsletters/create` opens the editor again and saves nothing. A Viewer can open the page but cannot save a draft.
- A stored audience filter with no usable value, a date that is not YYYY-MM-DD, or a missing or foreign segment now reaches nobody, not every contact. A newsletter send with a missing or foreign segment stops and is marked failed. Other such filters reach no contact, and a live sequence with such a filter exits its contacts. After you deploy and before you start the queue workers and the scheduler, run `php artisan audience-filters:check` and fix each listed segment, sequence or newsletter.

### Fixed

- The Dark appearance setting now changes the whole dashboard. Before, only the setting was saved and the pages stayed light. The System setting follows the dark mode of the OS, and the first paint of a page already has the selected theme.
- A dashboard URL with an id that is not a number, for example `/lists/abc`, now shows the 404 page. Before, some pages showed a 500 error.
- Every page shows dates in one format, for example "Dec 17, 2026", in the time zone of the account, so the dashboard chart, Contacts and Admin users give the same day for the same record. The schedule step says "Times are in UTC", and the unsubscribe metric is "Unsubscribed" on every page.
- On a phone, the switches, checkboxes, "Edit name" and "Edit title", the status filters, "Show only to…", "Use template" and the text fields are now 44 px or more. In "Who sees this section?", only the body scrolls, and Apply stays at the bottom of the dialog.
- On a phone, buttons, links, switches and editor toolbar buttons are now at least 44 x 44 px. Long names of tokens, tags, lists and blocks now wrap, and a long segment name ends with an ellipsis, so the row actions stay visible.
- The newsletter editor now says "Edit newsletter" for a saved newsletter. "Create newsletter" shows only for a new draft with no content. The SES setup steps, the main menu and each settings page now explain their technical words in plain English.
- Five tests no longer fail under CPU load or in parallel runs. The admin MCP log test uses its own log folder, the parser speed test compares CPU times, and four Vitest files load slow code before the test timeout starts.
- The error pages and the section headers in the email editor now follow the Dark appearance. Status colors, the topics table, the newsletter stat labels, the touch spacing and the token name error are more readable and consistent.
- In the email editors, the browser Back button now closes an open editor dialog ("Who sees this section?", Insert link, Insert block, Image gallery, Choose a template) and keeps you on the page with your edits. Back on a page with unsaved changes now asks "Leave without saving?" before the page changes.
- The newsletter wizard and the sequence step editor ask "Leave without saving?" before a sidebar link, a page link or the browser Back button removes unsaved changes. When a dialog is open, Back closes the dialog and keeps you on the page. A reload or a closed tab shows the browser prompt.
- On a phone or in a nested section, the header of a conditional section puts its sentence above its buttons, and the button labels stay on one line. Each header button has a target of 24 pixels, and 44 pixels on a touch screen. In the "Who sees this section?" dialog, Apply and Cancel stay at the bottom of the screen when the content scrolls. Each "Remove" button of a filter value now says which value it removes, for example "Remove tag vip".
- A Liquid error now names the part of the email in plain words (the subject, the preview text or the email content) and the tag that is wrong, for example "A {% if %} tag has no closing {% endif %} tag." The dashboard shows the error under the field with a "Learn about Liquid" link and scrolls to it after a failed save. The API and MCP keep the line number.
- A Viewer sees a view-only banner, and the save buttons and editors of the edit pages are off. A refused save shows a toast instead of an error page. When the session ends, the next save or page visit opens the login page with the message "Your session ended. Log in again.", and the login goes back to the page.
- Keyboard and screen reader users can use the dashboard more easily. The first Tab stop on each page is a "Skip to main content" link. The sidebar labels have a contrast of at least 4.5:1, and each page has one main heading.
- Screen readers now announce a form error, and the field points to its error. The contact form and the API token form show their errors in the page and mark required fields with the same asterisk. The sequence list and the segment rows use valid list and link markup.
- The floating setup guide no longer hides the end of a page. Pages keep empty space under the content while the guide shows, and on a phone the guide shows only its icon and count. The guide counts "setup tasks" and the dashboard card counts "SES steps", so each count says what it tracks.

## [0.4.0] - 2027-01-01

Google sign-in and the AWS role connection are new and off by default. We tested them with automatic tests only, not with a real Google client or a real AWS account. If you turn one on, test it with one user before your team uses it.

### Added

- An account can connect its AWS account through an IAM role that a CloudFormation stack makes, in place of access keys. The operator turns it on with `SES_ROLE_PRINCIPAL_ARN`.
- Google sign-in for existing users. It is off until the operator sets `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET`. It never creates an account, and two-factor authentication stays required.
- Visual automation emails now get UTM parameters on their links, like sequence emails. `utm_campaign` is the automation name and `utm_content` is the id of the email step.

### Changed

- A custom link domain becomes active only when a request through the domain reaches BYOMailer. Before, an active Cloudflare certificate was enough. An hourly check reports each active link domain that stops reaching the app.

### Fixed

- The visual automation list, builder and report pages now count each contact one time. A contact that entered an automation again no longer counts two times.
- The MCP step summary of an "opened email" or "clicked email" condition with no sequence now says that any email counts, and it shows the number of days.
- A chain of automations that start each other now stops after 5 starts, also when its waits are longer than 10 minutes.

### Security

- The Composer package `spomky-labs/cbor-php` has a new version, because it has a published security advisory. BYOMailer has no passkey sign-in, so it does not use the affected code.

## [0.3.0] - 2026-12-31

**This version has security corrections. Update as soon as possible.** Version 0.2.0 and earlier have the faults.

Before you update:

1. Make a backup.
2. If you want to keep the email logs for more than 90 days, set `EMAIL_LOG_RETENTION_DAYS`. The value `0` keeps all of them.
3. Look at the failed queue jobs. The app now deletes the failed jobs that are older than 30 days.

After you update:

1. Run `php artisan byomailer:doctor`.
2. Run `php artisan byomailer:contacts:duplicates`. It lists the contacts that have the same email in a different letter case, and changes nothing.
3. Look at the API tokens, the webhooks and the members of your team. Delete the ones that you do not know.
4. If you use an NGINX file from `deploy/nginx`, copy the new version.
5. If you run BYOMailer from the source, use PHP 8.4.1 or later.

The API now answers `400` or `422` to input that it cannot read. Before, it ignored this input.

### Security

- Contacts: the personal unsubscribe, preferences and opt-in links of a contact show as `[hidden]` in the dashboard, the exports, the API, the MCP tools and the logs. The links in the emails do not change and continue to work. The email log does not show the raw message.
- Team: an admin cannot archive the owner of the instance or change the role of the owner.
- Newsletters: **New newsletter** is now a form with a CSRF token, and only a person who can write can use it. A bookmark of `/newsletters/create` opens the list of newsletters.
- Network: BYOMailer refuses more reserved address ranges for the webhooks, the storage endpoint and the tracking domains. If `TRACKING_PROXY_IP` is a private address, the check of a tracking domain now fails.
- Login: each account has a limit of 20 tries per hour, from all addresses together. A known device has its own count, so another person cannot lock the owner out. The login accepts the email only as it is stored, in any letter case.
- Password: a password reset, and `byomailer:user:password`, revoke all the API tokens of the user. After a reset, create a new token for each integration. A password change on the **Password** page keeps the tokens.
- `byomailer:user:password` also shows a one-time login link.
- Email: a new email address on the **Profile** page needs the current password. The old address gets an email about the change.
- Logs and sessions: the access log of NGINX hides the query of each URL and the tokens in the links. The session does not keep the secret keys, the tokens and the codes of a form that has an error.
- The Composer and npm packages with published security advisories are updated.

### Added

- `GET /api/v1/contacts` has an `email` filter that returns the contact with this exact email. It is much faster than `search` when an account has many contacts.
- A "Link clicked" trigger for simple and visual automations. It starts when a contact clicks a link with a name in an email, for example a link named `black-friday`. In a visual automation, the trigger is one of the 1 to 5 entry points and follows the re-entry setting.
- The API newsletter endpoints and the MCP tools `create-newsletter-tool`, `update-newsletter-tool`, `create-sequence-step-tool` and `update-sequence-step-tool` accept `markdown_content` in place of `html_content`. The server converts the Markdown to HTML with the default styles of the dashboard editor. The API also accepts `markdown_content_b` for variant B of an A/B test.
- The MCP server has `view-account-profile-tool` and `update-account-profile-tool`. An AI client can read and change the postal address, the timezone and the sunset rule of the account. The MCP postal address warning names `update-account-profile-tool`.
- The MCP server can set the Reply-To address and the custom link domain of a sender identity, and it can check the link domain DNS record. It can also list, read, create and update email templates. An update to a template that a scheduled newsletter or a live sequence uses needs the confirmation of the user. The web form now refuses template HTML that is larger than 500 KB.
- MCP server: the new tools `list-lists`, `create-list`, `update-list`, `create-topic`, `update-topic` and `delete-topic` manage mailing lists and their topics. A change of the opt-in setting and a topic delete show a preview first and need the confirmation of the user.
- The MCP server can list, create, update, archive and restore saved segments. A filter change to a segment that a scheduled newsletter or a live sequence uses needs the confirmation of the user.
- The MCP server has tools for tags, contact attribute defaults and projects: `list-tags`, `rename-tag`, `delete-tag`, `list-contact-attributes`, `update-contact-attribute-default`, `list-projects`, `create-project`, `update-project` and `delete-project`. A tag delete and a project delete show a preview first and need the confirmation of the user.
- Link report: newsletters and sequence steps show the clicks of each link and the contacts who clicked it. Give a link a name in the Link name field of the editor or with the `data-bm-link` attribute. A named link keeps its clicks together when its URL changes. The API has `GET /api/v1/newsletters/{newsletterId}/links`, `GET /api/v1/sequences/{sequenceId}/steps/{sequenceStepId}/links` and their `/links/contacts` endpoints. The MCP server has `link-clicks-tool`.
- A custom tracking domain can use a CNAME record to AWS with the Cloudflare proxy on. The Caddy tracking proxy is now optional. The identity page shows the CNAME record for your AWS region.
- Visual automations have five new actions: send a webhook, set a custom attribute, remove the contact from a sequence, exit the automation, and start another automation.
- REST API and MCP server: the new `/api/v1/visual-automations` endpoints and the tools `list-visual-automations`, `visual-automation-details`, `view-visual-automation-options`, `create-visual-automation`, `update-visual-automation` and `set-visual-automation-status` build, read and run visual automations. A new automation is a draft. A status change through the MCP server shows a preview first and needs the confirmation of the user.
- A visual automation condition can check engagement, a custom attribute or a saved segment. An engagement condition checks for an open or a click in the last N days, in all mails or in one sequence. A random split sends a percent of the contacts to the Yes branch.
- Visual automations have goals and exit conditions. Each one is a tag, a list, a subscribed topic or a sequence. A contact that meets one leaves the automation, also from a delay. The contacts page counts and filters the converted and the exited contacts. The REST API and the MCP tools read and write them in `workflow.goals` and `workflow.exit_conditions`.
- A visual automation has a re-entry setting. With "Again after the contact leaves", a contact can enter the automation again after the earlier run ends, after an optional wait of 0 to 365 days. The default stays "Only one time".
- Visual automations have a "Send email" step. It sends one email to each contact. The builder, the report, the REST API and the MCP tools show the numbers of each step: sent, delivered, opened, clicked, bounced and unsubscribed.
- A visual automation can start when a custom attribute changes, when a new contact subscribes, when an unsubscribed contact subscribes again, or when an API call names a contact. A workflow can have 1 to 5 triggers. Each trigger starts its own path. `POST /api/v1/visual-automations/{id}/trigger` starts a live automation for one contact.

### Changed

- `GET /api/v1/newsletters` counts only the mails of the newsletters on the page. On an account with many mails, a small page or a filter is much faster. The response does not change.
- The API refuses input that it cannot read. A broken JSON body gets `400`. A list for a text parameter, a `per_page` that is not a whole number, a `cursor` that is not valid, an empty filter in `filters`, and a change of the `url` or the `events` of a webhook endpoint get `422`. Before, the API answered `200` and ignored the input, or answered `500`. An empty filter made a newsletter for all the contacts.
- The pages, the API and the MCP tools that show the number of contacts of a tag, a list, a topic or a sequence load faster on accounts with many contacts. The numbers do not change. On SQLite, the upgrade adds an index to three tables.
- The dashboard opens without a count of all the mails of the account. The statistics load after the page and can be 60 seconds old. The number of unsubscribes now counts the contacts that unsubscribed themselves, not the mails.
- The Docker image uses less memory. The PHP commands no longer use OPcache, because each command filled its own copy. The web server continues to use OPcache. To turn it on again for the commands, set `PHP_OPCACHE_ENABLE_CLI=1`.
- The two Docker Compose files start MySQL with `--performance-schema=OFF --mysqlx=OFF`. The next `docker compose up -d` creates the MySQL container again and keeps the data. To use `performance_schema` or the `sys` schema, remove the first option from the compose file.
- The email log no longer keeps the full list of mail headers (`mail.headers` and `mail.headersTruncated`) in `sns_payload`, so each row uses less space. The log page and `GET /api/v1/email-logs` do not show these keys for new events. `mail.commonHeaders` still has the sender, the recipient and the subject. The old rows do not change.
- The app deletes the email logs that are older than 90 days, one time each day. Before, it kept all of them. To keep them for a different time, set `EMAIL_LOG_RETENTION_DAYS` before you upgrade. To keep all of them, set it to `0`.
- A contact update that sends the same tags and lists again now queues no jobs for them. Before, each such update queued up to six jobs that did nothing. The visual automations and the webhooks also queue no job when the account has no live visual automation or no active endpoint.
- Horizon now uses two supervisors, not seven. The queue workers use approximately 60% less memory when the server is idle. `HORIZON_SENDING_MAX_PROCESSES` (default 2) and `HORIZON_BACKGROUND_MAX_PROCESSES` (default 4) set the maximum number of workers. The newsletters keep their own workers. The other queues share workers, so the webhooks wait while a large import runs. If you changed `config/horizon.php`, move your values to the new supervisors `sending` and `background`.
- The newsletter list opens before its metrics load. The list no longer downloads the body of each newsletter. The metrics of a newsletter that was sent more than 7 days ago can be 24 hours old.
- `composer.json` now requires PHP 8.4.1 or later. The locked packages already needed it, so an install on PHP 8.3 failed with a platform error.
- The scheduler now deletes the failed queue jobs that are older than 30 days, each day at 05:00 UTC. The first run after the upgrade deletes all the old failed jobs permanently. If you want to inspect or retry them, do so before you upgrade.
- The scheduler no longer keeps a PHP process in memory. The Docker image and Supervisor use the small shell loop `deploy/scheduler.sh`, and systemd uses a timer. Each of them starts `php artisan schedule:run` at the start of each minute. A Docker install needs no action. The old systemd and Supervisor files continue to work. To use the new files, do these steps:
  - systemd: Run `sudo systemctl disable --now byomailer-scheduler.service`. Copy `byomailer-scheduler.service` and `byomailer-scheduler.timer` from `deploy/systemd/` to `/etc/systemd/system/`, and set your folder and your user in the service. Then run `sudo systemctl daemon-reload` and `sudo systemctl enable --now byomailer-scheduler.timer`. Do not enable the service, because the timer starts it.
  - Supervisor: Copy the new `[program:byomailer-scheduler]` section from `deploy/supervisor/byomailer.conf`. Then run `sudo supervisorctl reread` and `sudo supervisorctl update`.
- The sequence page opens before its statistics are ready. The numbers show a placeholder until they load. The statistics also need fewer database queries and less memory on large sequences. The numbers do not change.
- Visual automations now refuse a workflow that the engine cannot run: a loop, two paths into one step, a condition path without a Yes or No branch, a step without a tag, list, topic or sequence, more than 200 steps, or a delay of more than one year. You cannot save a live visual automation. Pause it first. Activation checks the stored workflow again and names the step with the problem. You cannot delete a tag that an automation uses.

### Removed

- Server-side rendering (SSR). `npm run build` no longer writes `bootstrap/ssr/ssr.js`, and the app renders all pages in the browser. The app ignores `INERTIA_SSR_ENABLED`, so you can remove it from `.env`. If a process manager runs `php artisan inertia:start-ssr`, remove that process.

### Fixed

- The app is easier to read and to use with a keyboard or a screen reader. The sidebar text, the badges and the red, green and amber text have more contrast. Each page has a main heading and landmarks. The rows of the newsletter, segment and automation lists have a real link, and the copy buttons and the code blocks and the wide tables work with the keyboard. The pages that a contact opens from an email have the same corrections. The QR code of two-factor authentication keeps its colors with a dark operating system.
- With a dark operating system, some text was light on a light background, for example the warnings and the methods of the API reference. BYOMailer has a light theme only and now always uses it.
- Only an admin of the account can open or change the email identities, the AWS credentials, the storage settings and the AWS setup page. An Editor or a Viewer gets a 403, and the settings menu does not show these pages to them. The MCP tools that create or change an identity are admin-only too.
- An Editor or a Viewer no longer sees links to the admin-only pages on the dashboard, in the Setup Guide, on the list edit page, in the SES permission banner and on the Reputation page. In their place, a short text tells them to ask an admin of the account.
- In each list of the API, `links.next` and `links.prev` keep the filters and `per_page`. Before, the links had only the cursor, so a client that followed them got records without the filters.
- `GET /api/v1/email-logs` and `GET /api/v1/sequences` return each record one time when a client reads all the pages. Before, they could leave out records with the same time or the same name, and the live sequences or the drafts of a later page. A `cursor` of these two lists from before the update does not work after it.
- Sent emails have shorter HTML. The email no longer repeats the base font, size, and color on each paragraph. A template with `{{ content }}` in a paragraph no longer adds an empty paragraph above the content.
- The plain text part of an email is easier to read. A link shows as `text (url)`, list text stays next to its bullet, and an image link does not repeat the text link to the same page. Apostrophes and `&` no longer show as HTML entities in emails that BYOMailer sends one at a time.
- One person is one contact, also when the letter case of the email is different. Before, on SQLite, `Ada@example.com` was a second and subscribed contact, also after `ada@example.com` unsubscribed. The API, the MCP server, the dashboard and the import now find the first contact, and the contact keeps the first text of its email. If an old database has two contacts for one email and one of them unsubscribed, bounced or complained, none of them gets mail. `php artisan byomailer:contacts:duplicates` lists these contacts and changes nothing. SQLite ignores the letter case of A to Z only, so `JOSÉ@example.com` and `josé@example.com` stay two contacts there.
- An address on the suppression list gets no newsletter when its contact has capital letters in the email. Before, SQLite did not find the address in the list.
- Email events that come at the same moment for one contact, for example the clicks of a link scanner, no longer cause a deadlock on MySQL. If a deadlock occurs, the app applies the event again. The status of a mail no longer goes back from `opened` to `delivered` when the two events come together. A deadlock no longer stops a contact in a sequence when a step is skipped.
- The "Recipients" number of the latest newsletters on the dashboard counted a mail two times when it bounced, or when its contact unsubscribed or complained. It now shows the same number as the newsletter list.
- `docker stop` now stops the services of the container. Before, the container ignored the stop signal, and Docker killed it after 10 seconds, or after 60 seconds with Docker Compose. The queue worker can now finish its job before the container stops.
- Emails now fit phone screens. The email has a width limit of 640 pixels, a line height of 1.5, and images that shrink to the screen width. Dark mode does not change the colors of the email in clients that respect the light color scheme. Opt-in emails use the same layout as newsletters.
- `byomailer:status` shows the version of the Docker image, for example `0.3.0`. Before, it showed `1.0.0+no-version-set`. An image that you build from a clone shows `dev`.
- The installer tells you when your user cannot use Docker, and gives the fix. Before, it said that the Docker daemon did not answer.
- The unsubscribe, resubscribe, opt-in, and preference pages on a custom link domain load their scripts and styles from the link domain. Before, the pages were blank when `ASSET_URL` pointed at the main app host, because the browser blocked the scripts from the other host.
- The role list of each team member now shows the current role of the member. Before, it showed "Admin", and "Update" with no change made the member an admin. "Update" stays off until you pick a different role.
- The visual automation builder keeps the flow when you insert a condition on a connection. The next step goes to the Yes branch. A saved condition connection with no branch opens on the free branch. A new action never defaults to "Unsubscribe contact", and a step with no tag, list or sequence shows a link to make one. Errors show in the step that has the problem. The delay accepts only whole numbers, up to 365 days. The builder asks before you leave with unsaved changes, and it fits all steps in the canvas, with zoom buttons. The delete dialog shows the contacts at the step and the steps under a condition. The contacts page of an automation shows the enrollment status.
- Visual automations no longer stop or stay active forever. A chain of instant actions now runs in one minute. An action whose tag, list, or sequence was deleted is skipped. An add-sequence step ends when the contact finishes or leaves the sequence, or when the contact cannot get mail. A remove-tag or remove-list action removes only its own tag or list. Unsubscribed contacts are no longer enrolled.
- The weekly summary email no longer goes to a deactivated user or to a person who did not accept the invitation.

## [0.2.0] - 2026-11-26

BYOMailer runs in one container with no settings, and AI agents can install and operate it.

### Added

- Commands for AI agents and scripts: `byomailer:status`, `byomailer:doctor [--fix]`, `byomailer:token:create`, `byomailer:token:list`, `byomailer:token:revoke` and `byomailer:mcp:connect`. With `--json`, each command writes one JSON object to stdout. `byomailer:install` takes `--json` and `--with-token`, and returns a one-time login link and the `claude mcp add` line. `setup-url`, `user:list` and `user:password` also take `--json`.
- The instance-admin MCP server `byomailer-admin`. An agent starts it over stdio with `php artisan mcp:start byomailer-admin`. It has 15 tools to read the instance status, run the checks, manage users and tokens, and read the SES status. Set `MCP_ADMIN_ENABLED=true` to also serve it at `/mcp/admin` for owners.

### Changed

- The Docker image now runs all of BYOMailer in one container with no settings. It uses SQLite in the `/data` volume and makes its own app key. It runs the queue worker and the scheduler. When the SQS settings are set, it also runs the SES events poller. The last log line is the URL to open. Set `APP_DOMAIN` to get automatic HTTPS from the built-in Caddy server. MySQL, Redis and Horizon are the `mysql` profile of `docker-compose.yml`. Existing compose installs must add `COMPOSE_PROFILES=mysql` to `.env` and run `docker compose up -d --remove-orphans` one time.
- The setup page shows the form only for the correct setup token. Without the token, the page tells you how to find the setup URL. After the setup, `/setup` sends you to the login page.
- The dashboard shows the Amazon SES steps first: create the SES event queue, connect AWS, verify a sending domain and leave the SES sandbox. The AWS connection needs the queue, so the queue is the first step. Only the owner sees the link to the queue guide.
- The HTTP error pages (401, 403, 404, 419, 429, 500 and 503) say what happened and what to do next. They load no build assets.

### Fixed

- `php artisan db:seed` fills a new database with the demo data again. Before, it stopped at the first query with no tenant, and then at a factory state that does not exist.
- On MySQL, `php artisan tenancy:orphans` checks only the tables of the app database. Before, it also listed the tables of each other database that the database user can read.

## [0.1.0] - 2026-11-25

The first public release.

### Added

- The OpenAPI document in `docs/api/openapi.yaml`, with a Postman collection and a Postman environment. Each API endpoint has a summary, a description and its error responses.
- Example files for an install without Docker in `deploy/`: an NGINX server block, systemd units, a Supervisor file, and the Caddyfile of the tracking proxy.
- Newsletters with a block editor, audience filters, saved segments, scheduled sends and A/B tests on the subject or the content.
- Sequences: drip campaigns with a delay between steps and audience filters for each step.
- Automations that start when a contact joins a list, gets a tag, finishes a sequence or has an attribute change. A visual builder is also available.
- Contacts with lists, topics, tags and custom attributes. CSV import and export. A preference center and a one-click unsubscribe link (RFC 8058) for each contact.
- Reusable email templates and content blocks with `{{ variable }}` placeholders.
- Sends through the Amazon SES account of each account. SES events come back through SNS and one SQS queue, and the `ses-events:poll` worker reads them.
- Suppression of addresses that bounced or complained, and a reputation page with the rates that AWS monitors.
- Optional custom tracking domains and custom link domains for each sending identity.
- Teams with the admin, editor and viewer roles, and two-factor authentication.
- A REST API at `/api/v1` with OpenAPI docs, outgoing webhooks, and an MCP server at `/mcp` for AI agents.
- Warnings in the editor and before a send when the content has no unsubscribe link or the account has no postal address.
- Self-hosting with Docker Compose: web, Horizon, scheduler, the SES events worker, MySQL and Redis.
- A Docker image on GHCR for each release, for `linux/amd64` and `linux/arm64`, and `docker-compose.image.yml` to run it without a build.
- A first-run setup page at `/setup` and the `byomailer:install` command to create the owner of the instance.
- Invite-only and open registration modes, an owner role, user deactivation and account recovery commands.
- Optional MaxMind GeoIP, Rollbar error reports and S3-compatible media storage.

### Changed

- MCP: the server instructions, the tool descriptions and the error messages give the tool names that `tools/list` returns. Before, many texts named tools without the `-tool` suffix, for example `create-newsletter` for `create-newsletter-tool`. The tool names did not change.

- API and MCP: an update of a contact never changes its subscription. Only an add to a list or the new `POST /api/v1/contacts/{contactId}/subscribe` subscribes a contact again that an admin unsubscribed.

- Double opt-in: a list filter skips a contact of an opt-in list until the contact confirms. The dashboard, the automations, the API, MCP and the imports all send the opt-in email when they add a contact to an opt-in list. The topics of an opt-in list wait for the confirmation.

- A paused sequence or step keeps its due emails pending. When it goes live again, the emails that came due send within minutes. Before, the sender deleted them, and the contact stopped in the sequence.

- Contacts: for an address that bounced, **Subscribe** asks for a confirmation and removes the address from the suppression list. For an address that complained, the page hides **Subscribe**. Before, the contact looked subscribed but got no email.

- An image that you upload in the editor goes to your own S3 storage when you set one up, the same as the gallery. Before, it always went to the `public` disk.

- The scheduler sends the weekly summary email again, on Friday at 17:00 in the time zone of the account. It goes through the system mailer to each active team member.

- Visual automations enroll contacts. A list, tag or sequence change, or a finished sequence, enrolls the contact in each live visual automation with a matching trigger. Before, no code enrolled a contact.

- The MCP guide says that Claude.ai is not supported, because its connectors need OAuth and the server accepts only an API token.

- Newsletters: the wizard asks before a step change drops unsaved edits. "Send now" and "Schedule send" show the number of contacts, the email identity and the send time before they start. "Pick winner" asks for a confirmation. "Schedule send" and "Save draft" show a message. The newsletter list scrolls sideways on a phone.
- BYOMailer is licensed under the AGPL-3.0.
- API and MCP: each error on `/api/*` and `/mcp` is JSON, also when the request has no `Accept: application/json` header. Before, a missing token gave a redirect to the login page, and a validation error gave a redirect. A missing record gives `404` with the message `No contact with ID 5 exists in this account.`. A team member who is not an admin gets a `403` message on the webhook endpoints.
- The API schedules and sends a newsletter with the same checks as the dashboard and the MCP server, and returns the compliance warnings in `meta.warnings`. All three require a verified sender identity to schedule or send. When the send started first, each channel reports an error.
- A new contact with a blacklisted email is saved as unsubscribed in the dashboard, the MCP server and the import. The MCP server no longer refuses it. The API still refuses it with 422.
- The API subscribe endpoint now uses the suppression rule of the dashboard. It accepts `remove_suppression` to remove a bounce suppression of your client. A second unsubscribe in the dashboard keeps the first date and sends one webhook.
- The API deletes a scheduled newsletter, the same as the dashboard. A delete never removes a newsletter that started to send.
- A new newsletter gets the title "Untitled newsletter" in the dashboard, the API and the MCP server. The API changes the title and the projects of a newsletter in any status, the same as the dashboard. Saved content variables keep every key that you send, and each variable that the content uses gets an empty default.
- The newsletter list, the newsletter page and the dashboard show the same label for each newsletter status. An A/B test shows "A/B testing" everywhere.
- The sequence list, the sequence page, the step page and the dashboard read the sequence status labels from the server. They show the same label for each status.
- The MCP sequence tools return the stored status of a sequence and a step: "draft" or "live". set-sequence-status and set-sequence-step-status accept "draft", and they still accept "paused" as the same value.
- The dashboard keeps each sequence variable default that you save, also for a variable that no step uses yet. The API and the MCP tools already did this.

### Removed

- Plausible analytics. The app loads no analytics script.
- The in-app release notes page and `resources/release-notes.json`. `/documentation/release-notes` now redirects (301) to the release notes page of the docs on byomailer.com.

### Fixed

- Contact import: after the upload, the list page opens with a message that gives the number of contacts and of skipped rows. The Imports table updates while the import runs and shows the skipped rows. A file with no email column or no valid email shows an error under the file field. The import also accepts the column names `E-mail` and `Email address`.
- Automations and sequences: **Go live** on a visual automation saves the unsaved changes first. When the server blocks a status change, the page shows the reason. The activate dialog of a sequence or step counts the contacts and the due emails. The status switches, the step buttons and the selects have accessible names, and the automation rows show a focus ring.
- Team members share the contacts, lists, tags, topics and contact attributes of the client.
- Sign-up and onboarding: the login page links to the sign-up page when registration is open. The AWS credentials step shows each validation error under its field, and tells the user to reload the page when the session expired. The two-factor code inputs have labels for screen readers.
- Settings: the delete of an API token, the disable of two-factor authentication, new recovery codes and the archive of a team member ask for a confirmation first. Viewers see the Storage and AWS credentials actions disabled, with a note. Only admins see Webhooks in the settings menu. A failed quota refresh shows its error.
- The preference center shows a contact who unsubscribed from all emails as unsubscribed, with a "Subscribe again" button. Before, it showed each topic as subscribed. The profile page puts the time zone, the postal address and the sunset rule under "Team settings". The instance owner sees why the account cannot be deleted.
- Team members share the AWS credential, the sequences and the automations of the client. An automation runs for each contact of the client, also for a contact that another member added.
- The unsubscribe links work for an email that a team member sent and for an opt-in email.
- New SES keys keep the SNS topic, the tenant and the permission checks of the credential.
- A new sender identity sends to SES only the tracking events that the wizard chose.
- The variables inside a block get their values. An array attribute value renders as JSON.
- The variable detection reserves `postal_address`.
- The automation validation refuses the type `multistep`, which never ran.
- The Docker health check passes when `APP_URL` has a public domain.
- The `ses-events` worker confirms the SNS subscription when the SQS queue is in another AWS account.
- The AWS onboarding no longer asks for `SNS_WEBHOOK_ENDPOINT`. The contacts page and the blocked digest email have correct text.
- An A/B test fires the `newsletter.sent` webhook event one time, when the dashboard or the API picks the winner.
- API: `PUT /contacts/{contactId}` accepts the current email. A draft newsletter keeps its `email_identity_id`. The sequences count completed contacts.
- OpenAPI: each operation has a unique `operationId`. The lists show `links` and `meta`. The sequence `status` filter shows its values. The sequence list and the sequence record have one schema each. `current_only` of the step mail export is deprecated, because the export ignores it.
- Email logs: the table scrolls on a phone, the filters and page buttons have names for screen readers, and a filter with no results says so. Screen readers announce toasts. The sidebar keeps a section active on its detail pages. The reputation rates name the review and pause levels in text.
- Filters: if a filter does not save, its error shows under the filter and the editor stays open. The API and the dashboard give plain errors for an empty tag, list, topic or attribute filter. The Enter key on the Archive button no longer opens the segment. The segment tables scroll on a phone. A double click in the topic dialog creates one topic.
- Contacts: **Unsubscribe** and the removal of an attribute ask for a confirmation. The remove buttons on tags and lists, the copy button and the attribute buttons work with the keyboard and on phones. The contacts table marks unsubscribed contacts, and an empty filter result offers **Clear filters**.
- The two light text colors (`--bm-text-3` and `--bm-text-4`) are darker, so small labels, dates and counts reach the WCAG AA contrast of 4.5:1.
- Email identities: you cannot remove an email identity while a scheduled or sending newsletter, a live sequence step or a list opt-in email uses it. The remove dialog lists these items. The add wizard shows why a local part or a MAIL FROM domain is not valid. The pages work on a phone, and the removal of a custom tracking or link domain asks for a confirmation.
- API reference: the sequence and sequence step stats responses show `id`, `sequence_id` and `delay_days` as integers. The newsletter `filters` items show as objects.
- The API reference shows the 422 error fields of `POST /contacts/{contactId}/subscribe` and `DELETE /newsletters/{newsletterId}`, and the 422 response of `POST /newsletters/{newsletterId}/test-mail`. Before, the test mail endpoint did not show a 422 response.
- A saved audience filter with an unknown category or match mode matches no contact. Before, it could send to more contacts than the filter selects.
- An automation that you save in the dashboard stores its list, tag and sequence ids as numbers, the same as the MCP tools.
- The dashboard saves an edit of a paused automation that adds contacts to a draft sequence. Before, it refused every edit of such an automation.
- The MCP guide gives Claude Desktop an `mcp-remote` entry. Claude Desktop did not accept the old HTTP entry.
- A custom attribute change in the dashboard no longer overwrites an attribute that another request saved at the same time.
- When a contact unsubscribes while an admin subscribes it again, the unsubscribe of the contact stays.
- A list removal through the API or the MCP server now runs the list automations and the sequence list filters. An add to a list never changes the subscription. An unsubscribed contact stays unsubscribed. Before, the API list upsert and MCP create-contact subscribed a contact again after an admin unsubscribe.
- Email identities: you cannot remove an email identity while a paused sequence has a live step that sends from it. Before, the check missed paused sequences, and the step failed to send when the sequence went live again.
- A saved date, engagement, attribute or location filter with an unknown operator, time window or field matches no contact. Before, it could match every contact and send to more contacts than the filter selects.
- When a scheduled newsletter starts to send before you unschedule it, the dashboard, the API and the MCP server now report an error. The API `status: draft` also clears `scheduled_at`.
- A newsletter cannot be scheduled or sent from an email identity that is being removed at the same time.
- Lists: a duplicate list name gives a validation error on the dashboard and in the API. Before, it gave a server error. The API refuses to delete a list when a newsletter that is not sent, a sequence, a segment or an automation uses the list or one of its topics. The `422` error names each item.
- The MCP tools refuse an invalid audience filter. Before, they removed it without a message, and the audience became larger.
- The dashboard checks the newsletter body for unsafe HTML and a 500 KB size limit, the same as the API and the MCP server. Changes to a newsletter that started to send now fail with an error. A change to a scheduled newsletter fails when it leaves a blank subject or body.
- The API and the MCP server refuse a change that leaves a scheduled newsletter with a blank subject or body. Setting filters removes a saved segment. The MCP server applies the email template at send time, and it refuses an HTML body that it cannot convert to plain text.
- A newsletter starts one send only. When the scheduler, the dashboard and the API try to send or change one newsletter at the same time, only the first change applies. A send job does not send a newsletter that went back to draft.
- The opt-in email no longer goes to a suppressed address, or from an account that the sending gate blocks.
- On MySQL, a schedule change that kept the same values reported that the send had started. For example, the API `status: draft` on a draft, or a schedule saved again at the same time. These changes now succeed.
- The API and MCP sequence list filter `status=paused` returns the paused sequences. A paused sequence has the status `draft`.
- The dashboard refuses to save a live sequence step without a subject or content. The step editor also refuses unsafe HTML and content over 500 KB.
- A sequence step uses the name of the sequence author as the from name when the sender identity has no name.
- SES events start again on their own after AWS disables an event destination. SES disables the SNS destination of a configuration set when it cannot publish to the topic, for example while AWS suspends the account. A new hourly command, `ses:enable-event-destinations`, enables it again with the same event types and topic.
- A mail that SES cannot render now shows the status failed with the SES error message. Before, the app ignored the SES "Rendering Failure" event, and the mail stayed pending.
- Docker starts the `ses-events` poller again after each exit. The service now uses `restart: always` in `docker-compose.yml` and `docker-compose.image.yml`. When the poller does not run, the SES events stay in SQS and the mails stay in the status sent.
- A "none of these" filter on a deleted or renamed tag, list or topic matches no contact. Before, it excluded nobody, and the audience became larger.
- The step contacts page shows a failed mail as "Failed" with its failure reason. Before, it showed "Pending".
- A complaint or a bounce suppresses the contact when another team member created the suppression row of the address. Before, the SES event failed and the contact stayed subscribed.
- The API refuses to rename or delete a tag that a saved filter of a newsletter, a sequence, a sequence step or a segment uses. A tag delete now runs the removed-tag automations for each contact.
- A failed newsletter no longer blocks the rename or the delete of a tag that its filters use.
- Topics: the dashboard and the API refuse to delete a topic when a newsletter that is not sent, a sequence, a segment or a visual automation uses the topic. The dashboard shows the reason in an error message. The API returns `422` and names each item.
- A link whose address comes from a `{{ variable }}` now gets the UTM parameters in bulk newsletters sent through SES. A signed link (with a `signature` parameter) and the one-click unsubscribe link never get UTM parameters.
- Lists: the double opt-in switch on the edit page turns on and shows its fields. **View contacts** on a list opens the contacts of that list. The list pages say "list", not "segment".

### Security

- The Viewer role has read-only access in the dashboard, the API and the MCP server.
- A Viewer cannot change the time zone, the sunset policy or the postal address of the account on the profile page.
- API tokens have a read or a read-and-write access level and an optional expiration.
- The contact mail page shows the email HTML in a sandboxed frame.
- The app escapes contact values in the HTML part of an email.
- The contact CSV export escapes cells that start with a formula character.
- The REST API has a rate limit of 300 requests a minute for each user (`API_RATE_LIMIT`). The test email buttons in the dashboard have the same limit as the API test email: 5 a minute.
- A contact import file can be 20 MB at most. The app uses PhpSpreadsheet 1.30.8.
- The editor uses prosemirror-view 1.42.9. This version fixes a paste XSS.
- The app refuses a link domain that another client already uses.
- The double opt-in sender of a list must be an email identity of the same client.
- The demo seeder (`php artisan db:seed`) refuses to run when `APP_ENV` is `production`.
- New `TRUSTED_PROXIES` and `SESSION_SECURE_COOKIE` settings.
- Dependency update for known advisories: Laravel 13.43, Guzzle 7.16, the Symfony 8.1 components, CommonMark 2.10, Laravel Excel 3.1.70, Vue 3.5.45, and the `npm audit fix` set. The audience preview routes use the new `EnforceReadAccess` middleware.
- Each response sends `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff` and `Referrer-Policy: strict-origin-when-cross-origin`. Another site cannot show the app in a frame.
- The WebAuthn libraries that Fortify loads (`web-auth/webauthn-lib`, `web-auth/cose-lib`, `spomky-labs/pki-framework`, `spomky-labs/cbor-php`) are updated to versions that fix 40 known security advisories.

[Unreleased]: https://github.com/amedina068/byomailer/compare/v0.5.0...HEAD
[0.5.0]: https://github.com/amedina068/byomailer/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/amedina068/byomailer/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/amedina068/byomailer/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/amedina068/byomailer/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/amedina068/byomailer/releases/tag/v0.1.0
