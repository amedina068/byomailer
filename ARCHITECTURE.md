# BYOMailer Architecture

## Overview

BYOMailer is a self-hosted email marketing app. Each account connects its own Amazon SES account, and BYOMailer sends all campaign email through that SES account.

An account manages contacts, lists, tags and segments. It sends newsletters (one-time campaigns) and sequences (drip campaigns). Automations and visual automations move contacts between lists, tags and sequences. The same data is available in the dashboard, in a REST API and in an MCP server for AI agents.

**Tech stack:**

- Laravel 13 with the streamlined skeleton (`bootstrap/app.php`) on PHP 8.4
- Inertia 3, Vue 3, Vite, Tailwind CSS 4 and shadcn-vue for the dashboard
- Fortify (web authentication), Sanctum (API tokens) and laravel/mcp (the MCP server)
- Horizon (Redis queues), Scramble (the OpenAPI document) and Spatie Media Library (uploads)
- `maatwebsite/excel` (imports and exports) and the AWS SDK for PHP

The one-container Docker image uses SQLite and the database queue. MySQL with Redis and Horizon is an option. The tests and local development use SQLite.

This file describes the code on `main`. When you change a table, a route group, a send path or a tenancy rule, change this file in the same pull request.

For the visual rules of the dashboard, read [DESIGN_SYSTEM.md](DESIGN_SYSTEM.md). For the contribution rules, read [CONTRIBUTING.md](CONTRIBUTING.md).

---

## Domain Concepts

| Concept | Description |
|---------|-------------|
| **Client** | The tenant (an account). It owns all contacts, campaigns and AWS settings. It has a time zone, a postal address and a sunset period (`sunset_inactive_days`). |
| **User** | Belongs to one client. The team role is `admin`, `editor`, `viewer` or `invited`. The `is_owner` flag marks a person who runs the instance. |
| **InstanceSetting** | A key and a value that the owner sets in **Admin > Settings**, for example the registration mode. |
| **EmailCredential** | The AWS access key, the SES region, the SNS topic, the SES tenant name and the SES quota of a client. A client has one SES credential. |
| **EmailIdentity** | A sending domain in SES. It has its own configuration set, open and click tracking flags, a reply-to address, a custom tracking domain and a custom link domain. |
| **EmailIdentityDnsRecord** | One DNS record that the domain owner must publish: DKIM, MAIL FROM or DMARC. |
| **Contact** | A person who gets email. It has custom attributes (`extra_attributes`), an unsubscribe state, a soft bounce count and a last engagement time. |
| **MailList** | A list of contacts (table `lists`). A list can need double opt-in (`opt_in_enabled`). |
| **Topic** | A subject inside a list. A contact can subscribe to a topic or leave it in the preference center. |
| **Tag** | A label on contacts. Tag names are unique in a client. |
| **ContactAttribute** | A custom attribute name, with a default value for `{{ variable }}` placeholders. |
| **Segment** | A saved audience filter. A newsletter or a sequence can refer to a segment, and then the segment filters apply. |
| **Project** | A folder for newsletters, sequences, automations and visual automations, through the polymorphic `projectables` table. |
| **Newsletter** | A one-time campaign. It has audience filters, content variables, a schedule and an optional A/B test. |
| **Sequence** | A drip campaign. A contact joins it and gets its steps one after the other. |
| **SequenceStep** | One email of a sequence, with a delay in days or hours and optional step filters. |
| **Message** | The subject, the sender and the content of a newsletter variant, a sequence step or a list opt-in email (polymorphic `messageable`). |
| **EmailTemplate** | An HTML shell with a `{{ content }}` slot. A message can use a template. |
| **Block** | A reusable HTML block that a message can insert. |
| **ContactMail** | One email to one contact. It records the status and the SES event times: sent, delivered, opened, clicked, bounced, complained and unsubscribed. |
| **ContactMailClick** | One link click in a contact mail. It stores the URL, the link name (when the link has one), the user agent and the IP address. |
| **TestMail** | A test send of a newsletter or a step to the inbox of a user. |
| **Automation** | A rule: when a condition occurs, do one or more actions. |
| **VisualAutomation** | A workflow graph with trigger, action, delay and condition nodes. Each contact in it has a **VisualAutomationEnrollment** and one **VisualAutomationContactStep** for each node. |
| **VisualAutomationEmail** | The email of one `send_email` node. The subject, the sender and the body are in its **Message** (`messageable`), not in the workflow JSON. |
| **BlacklistedEmail** | An address that BYOMailer does not send to, for example after a hard bounce or a complaint. |
| **ContactImport** | A CSV or spreadsheet import into a list, processed in a job batch. |
| **EmailLog** | A log row of one SES call or one SES event. |
| **WebhookEndpoint** | An outgoing webhook of a client. **WebhookDelivery** is one attempt to send an event to it. |
| **UserStorageSetting** | The S3 or R2 bucket of a user for uploaded images. |

---

## Database Schema

These are the application tables and their columns. Run `php artisan migrate` on an empty database to see the full schema. Most tables also have `created_at` and `updated_at`.

### Accounts and the instance

```
clients
├── id, uuid, name, slug, email, role (customer|admin), timezone
└── sunset_inactive_days, postal_address

users
├── id, uuid, client_id (FK), name, email, password, email_verified_at
├── role (admin|editor|viewer|invited), is_owner (bool)
├── invite_expires_at, archived_at, deactivated_at
└── two_factor_secret, two_factor_recovery_codes, two_factor_confirmed_at, remember_token

instance_settings
└── key (primary key), value
```

No route or policy reads `clients.role` at this time.

### AWS and sending identities

```
email_credentials
├── id, client_id (FK), user_id (FK), type, access_key, secret_key, region
├── aws_account_id, tenant_name, enforcement_status
├── sns_topic_arn, sns_subscription_arn, sns_subscription_confirmed_at
├── production_access_enabled, sending_enabled, max_24_hour_send, max_send_rate, sent_last_24_hours, quota_fetched_at
├── can_create_template, can_delete_template, can_send_bulk_email, can_send_email
├── permissions_checked_at, permissions_alert_count, permissions_alerted_at
└── configuration_set_name, open_tracking_enabled, click_tracking_enabled, custom_tracking_domain (older columns, now on email_identities)

email_identities
├── id, uuid, client_id (FK), user_id (FK), email, original_email, name, domain, region
├── mail_from_subdomain, identity_status (pending|verifying|verified|failed), verified_at, last_status_check_at
├── configuration_set_name, configuration_set_created_at, tenant_associated_at
├── open_tracking_enabled, click_tracking_enabled
├── custom_tracking_domain, custom_tracking_domain_verified_at
├── custom_link_domain, custom_link_domain_verified_at, cf_custom_hostname_id
└── reply_to_email, reply_to_name

email_identity_dns_records
└── id, email_identity_id (FK), type, name, value, priority, purpose, verified_at
```

BYOMailer encrypts the AWS keys with `APP_KEY`. If the key changes, the users must enter the AWS keys again.

### Contacts and audiences

```
contacts
├── id, uuid, client_id (FK), user_id (FK), name, email, extra_attributes (JSON)
├── timezone, country, unsubscribed_at, unsubscribed_by_contact
└── soft_bounce_count, last_engaged_at, sunset_at

lists
└── id, uuid, client_id (FK), user_id (FK), name, opt_in_enabled

contact_list (pivot): contact_id, list_id, opted_in_at
topics: id, uuid, client_id (FK), user_id (FK), list_id (FK), name, description
contact_topic (pivot): contact_id, topic_id, subscribed_at, unsubscribed_at
tags: id, uuid, client_id (FK), user_id (FK), name
contact_tag (pivot): contact_id, tag_id
contact_attributes: id, uuid, client_id (FK), user_id (FK), name, default_value
segments: id, client_id (FK), name, description, filters (JSON), archived_at
blacklisted_emails: id, client_id (FK), user_id (FK), email, reason
contact_imports: id, client_id (FK), user_id (FK), list_id, batch_id, status, original_filename,
                 total_count, processed_count, skipped_count, error_message
```

### Campaigns and content

```
newsletters
├── id, uuid, client_id (FK), user_id (FK), title
├── status (draft|scheduled|queued|ab_testing|sent|failed), scheduled_at, sent_at
├── filters (JSON), segment_id (FK), content_variables (JSON)
├── template_name, ab_test_enabled, ab_template_name, ab_test_winner_variant
└── total_contacts_reached, last_dispatched_contact_id

sequences
└── id, client_id (FK), user_id (FK), name, status (draft|live), filters (JSON), segment_id (FK), content_variables (JSON)

sequence_steps
└── id, sequence_id (FK), status (draft|live), delay_days, delay_type (days|hours), filters (JSON)

contact_sequence (pivot): contact_id, sequence_id, completed_at

messages
├── id, client_id (FK), user_id (FK), messageable_type, messageable_id, variant
├── email_identity_id (FK), email_template_id (FK), subject, from_email, from_name, preview_text
└── html_content, text_content, markdown_content, template_slot_content

email_templates: id, client_id (FK), user_id (FK), name, html_content, is_default, archived_at
blocks: id, uuid, client_id (FK), user_id (FK), name, html_content
projects: id, uuid, client_id (FK), user_id (FK), name
projectables (polymorphic pivot): project_id, projectable_type, projectable_id
```

### Sent mail and events

```
contact_mails
├── id, uuid, client_id (FK), contact_id (FK), mailable_type, mailable_id
├── subject, from_email, from_name, template_data (JSON), message_id (SES), status, failure_reason
├── scheduled_at, reserved_at, sent_at, delivered_at, opened_at, clicked_at
├── bounced_at, rejected_at, complained_at, unsubscribed_at
└── open_ip_address, open_user_agent, open_timezone, open_country, open_city

contact_mail_clicks: id, contact_mail_id (FK), contact_id (FK), link, link_name, user_agent, ip_address, clicked_at
test_mails: id, uuid, client_id (FK), user_id (FK), mailable_type, mailable_id, sent_at
email_logs: id, client_id (FK), provider, operation, recipient, message_id, status, error,
            request_payload, response_payload, sns_payload, logged_at
```

The `mailable` of a contact mail is a `Newsletter`, a `SequenceStep`, a `MailList` (the opt-in email) or a `TestMail`.

### Automations

```
automations: id, client_id (FK), user_id (FK), name, type, condition (JSON), actions (JSON), is_live
visual_automations: id, client_id (FK), user_id (FK), name, status, workflow (JSON), reentry, reentry_wait_days
visual_automation_enrollments: id, visual_automation_id (FK), contact_id (FK), active_contact_id, status, enrolled_at, completed_at, exit_reason
visual_automation_contact_steps: id, enrollment_id (FK), node_id, status, wait_until, next_check_at, processed_at
visual_automation_emails: id, client_id (FK), visual_automation_id (FK), node_id (unique for each automation)
```

### Integrations

```
webhook_endpoints
├── id, uuid, client_id (FK), user_id (FK), url, secret, description, events (JSON), active
└── disabled_reason (manual|auto_failures), consecutive_failures, last_triggered_at, disabled_at

webhook_deliveries
├── id, uuid, client_id (FK), webhook_endpoint_id (FK), event_type, payload, status, attempts
└── response_status, response_body, error, dispatched_at, delivered_at

user_storage_settings
├── id, client_id (FK), user_id (FK), provider (s3|r2), bucket, region, endpoint
└── access_key_id, secret_access_key, public_base_url, path_prefix, is_verified
```

### Framework and package tables

- `personal_access_tokens`: Laravel Sanctum
- `media`: Spatie Media Library
- `jobs`, `job_batches`, `failed_jobs`: the Laravel queue
- `cache`, `cache_locks`, `sessions`, `password_reset_tokens`: Laravel

---

## Model Relationships

```
Client
├── hasMany: Users, Contacts, mailingLists (MailList), Tags, Projects, Newsletters, Sequences, Segments,
│            Automations, BlacklistedEmails, EmailCredentials, EmailIdentities, ContactAttributes,
│            Messages, ContactMails, EmailLogs, ContactImports, storageSettings, EmailTemplates, Blocks
└── hasOne: sesCredential (EmailCredential)

User
├── belongsTo: Client
├── hasOne: sesCredential (EmailCredential), storageSetting (UserStorageSetting)
└── uses: HasApiTokens (Sanctum), TwoFactorAuthenticatable (Fortify), InteractsWithMedia (`gallery`)

Contact
├── belongsToMany: lists (MailList), Tags, Topics, Sequences
└── hasMany: mails (ContactMail), visualAutomationEnrollments

MailList:     belongsToMany Contacts, hasMany Topics, morphOne Message (the opt-in email)
Newsletter:   belongsTo Segment, morphOne message / messageA / messageB, morphMany ContactMails, morphToMany Projects
Sequence:     belongsTo Segment, hasMany steps (SequenceStep), belongsToMany Contacts, morphToMany Projects
SequenceStep: belongsTo Sequence, morphOne Message, morphMany ContactMails
Message:      belongsTo EmailIdentity, template (EmailTemplate), morphTo messageable
ContactMail:  belongsTo Contact, Message, morphTo mailable, hasMany clicks (ContactMailClick)
EmailIdentity:    hasMany dnsRecords (EmailIdentityDnsRecord)
VisualAutomation: hasMany enrollments → hasMany steps (VisualAutomationContactStep)
WebhookEndpoint:  hasMany deliveries (WebhookDelivery)
```

---

## Multi-Tenancy

The `Client` is the tenant. Each resource model has a `client_id` column and uses the `BelongsToClient` trait (`app/Models/Concerns/BelongsToClient.php`). The trait does two things:

- It adds the global scope `ClientScope`.
- When a record is created with no `client_id`, it sets `client_id` from `Tenant::id()`.

`App\Support\Tenant` holds the current tenant as a hidden Context value. `SetTenantFromAuthenticatedUser` sets the value when a user authenticates through the session guard or through a Sanctum token. Laravel copies the Context value into each job that the request dispatches.

`ClientScope` adds `where client_id = <tenant>` to each query. A query with no tenant matches no rows. Outside production, it also throws `MissingTenantException`, so a test finds the fault.

Code with no request uses one of two patterns:

- To work for one client in a command, a scheduled task or a job, wrap the work in `Tenant::run($clientId, ...)`.
- To scan all clients, start the query with `withoutGlobalScopes()` and filter by `client_id` in the code.

The unsubscribe, resubscribe, opt-in and preference links have no logged-in user. `SetTenantFromContactMailLink` reads the `{contactMail}` uuid in the path and runs the request as the client of that mail.

`tenancy:orphans` lists the rows whose `client_id` has no client. It changes no data.

---

## Application Layers

### Actions (`app/Actions`)

An action is a small class with one public method, for example `CreateMailList`, `SubscribeContact`, `UnsubscribeContact`, `UpsertContact`, `PickAbTestWinner` and `SaveSesCredential`. The dashboard controllers, the API controllers and the MCP tools share the actions.

`CreateAccount` creates a client, its first user with the team role `admin`, and the default email template. `Actions\Fortify\CreateNewUser` and `Actions\Instance\CreateInstanceOwner` call it.

### Services (`app/Services`)

| Service | Job |
|---------|-----|
| `SesClientManager` | Builds the SES clients and the mailer settings from the credential of a user. Reads the quota and the IAM permissions. |
| `UserMailerFactory` | `mailerFor($user)` gives a mailer with the SES credential of the user. |
| `EmailSendingGate` | `evaluate($user)` returns a `SendDecision`. It blocks a deactivated user and an AWS account where SES paused sending. |
| `SendableContentCheck` | `problems()` finds a blank subject or a blank body. `warnings()` finds content without `{{ unsubscribe_url }}` and an account without a postal address. |
| `NewsletterTransport` | Sends one chunk through SES bulk templates, or through the default mailer when `mail.use_ses_api` is false. Gives the chunk size from the SES send rate. |
| `SesBulkEmailService` | Creates and deletes the SES templates of a newsletter, and calls `SendBulkEmail` with the tenant, the configuration set and the `List-Unsubscribe` headers. |
| `SendNewsletterService`, `NewsletterScheduleService` | Send a newsletter in chunks. Schedule, unschedule and queue a newsletter. |
| `SequenceStepScheduler`, `SequenceStatusService` | Create the scheduled mails of sequence steps. Switch sequences and steps on and off. |
| `AutomationRunner`, `AutomationStatusService` | Run the actions of an automation for one contact. Switch automations on and off. |
| `VisualAutomationEngine` | Enrolls contacts and processes the nodes of a visual automation. |
| `VisualAutomationActions` | Runs the `webhook`, `set_attribute` and `remove_from_sequence` actions of a visual automation for one contact. |
| `VisualAutomationEmailSender` | Sends the email of a `send_email` node to one contact, with the sequence send rules and a fixed failure reason. |
| `SequenceAnalyticsService` | Counts the contacts and the mails of a sequence and its steps. Read [Sequence statistics](#sequence-statistics). |
| `LinkClickReport` | Groups the clicks of one newsletter or one sequence step by link. Read [Named links and the link report](#named-links-and-the-link-report). |
| `VisualAutomationEmailStats` | Counts the sent, delivered, opened, clicked, bounced, unsubscribed and failed contacts of each `send_email` node. |
| `VisualAutomationConditionEvaluator` | Evaluates the engagement, attribute, segment and random split conditions of a visual automation. |
| `VisualAutomationGoalChecker` | Checks the goals and the exit conditions of a visual automation for one contact, and finds the active enrollments whose contact meets one. |
| `VisualAutomationStatusService` | Switches visual automations on and off. Before activation, it checks the stored workflow again under a row lock. |
| `ContactFilterService`, `FilterPreparationService` | Apply the stored audience filters to a contact query. An unknown filter value matches no contact. |
| `EmailIdentityProvisioningService` | Creates the SES domain identity, the MAIL FROM domain, the configuration set and the tenant link. Refreshes the status and changes the tracking flags. |
| `SesConfigurationSetService`, `SesDomainIdentityService`, `SesTenantService`, `SnsTopicService` | Wrap the SES and SNS API calls. |
| `SesPermissionChecker` | Finds the IAM permissions that the AWS key does not have. |
| `TrackingDomainVerifier`, `LinkDomainVerifier`, `CloudflareClient` | Activate the custom tracking domains and the custom link domains. |
| `DmarcVerifier`, `DnsResolver` | Read the DNS records that a sending domain publishes. |
| `WebhookDispatcher` | Creates the deliveries of an event for each active endpoint. |
| `SunsetPolicy` | Selects the contacts that the sunset sweep marks as inactive. |
| `UserFilesystemManager` | Gives the storage disk of a user. |
| `SsrfGuard` | Refuses a private or local host for webhooks and custom storage endpoints. |

### Jobs (`app/Jobs`)

| Queue | Jobs |
|-------|------|
| `newsletter` | `DispatchNewsletterBatchJob`, `SendNewsletterJob`, `SendNewsletterChunkJob` |
| `sequences` | `SendSequenceContactMailJob`, `SendOptInEmailJob` |
| `automations` | `RunAutomationForContactJob`, `ProcessVisualAutomationEnrollmentJob` |
| `ses-events` | `ProcessSesEventJob` |
| `tracking-domains` | `VerifyTrackingDomainJob` |
| `webhooks` | `DeliverWebhookJob`, `SendVisualAutomationWebhookJob` |

Other jobs are `ProcessContactImportBatchJob`, `BackfillTopicSubscribersJob` and `SyncContactToByomailerList`. The last job adds a new user to a list in another BYOMailer instance, only when `BYOMAILER_API_URL` and the related settings exist.

Horizon runs on Redis. Only the owner can open `/horizon`. `config/horizon.php` has two supervisors, because each supervisor and each idle worker uses approximately 50 MB of memory:

| Supervisor | Queues, in the order that a worker reads them | Workers |
|------------|-----------------------------------------------|---------|
| `sending` | `newsletter` | 1 to `HORIZON_SENDING_MAX_PROCESSES` (2) |
| `background` | `ses-events`, `automations`, `sequences`, `tracking-domains`, `default`, `webhooks` | 2 to `HORIZON_BACKGROUND_MAX_PROCESSES` (4) |

The newsletters have their own supervisor, because the chunks that wait for the send rate stay in the queue during the full send. In `background`, the queues with short jobs come first. While a large import runs in `default`, the webhooks wait.

A supervisor gives its `tries` and `timeout` to a job that sets none. If the timeout of the queue is shorter, set `$timeout` in the job. `HorizonSupervisorsTest` fails when a queue has no supervisor, or when a job can run longer than the limit of its queue.

### Events and listeners

The contact events are `ContactSubscribed`, `ContactUnsubscribed`, `ContactResubscribed`, `ContactListsSynced`, `ContactTagsSynced`, `ContactSequencesSynced`, `ContactSequenceFinished` and `ContactAttributesChanged`. The campaign events are `NewsletterSent` and `SequenceStepSent`.

Laravel finds the listeners in `app/Listeners`. The listeners run the automations and enroll contacts in visual automations. They also schedule the first sequence step, remove contacts that no longer match the sequence filters, and send the outgoing webhooks. `EventListenerRegistrationTest` counts the listeners of each event.

An event queues a job only when the job has work. A sync that adds and removes no list or tag fires no event. The listeners that enroll contacts need a live visual automation of the client. `AdvanceVisualAutomationOnSequenceFinished` needs an active enrollment of the contact, and `WebhookEventListener` needs an active endpoint. `shouldQueue()` reads the database for each event. It uses no cache, so a new automation or endpoint gets the next event.

### Support (`app/Support`)

| Class | Job |
|-------|-----|
| `Tenant` | The current tenant. Read [Multi-Tenancy](#multi-tenancy). |
| `InstanceSetup`, `InstanceSettings`, `Registration` | The first-run state, the instance settings and the registration mode. |
| `AutomationDefinition` | The validation of the automation conditions and actions. The dashboard and the MCP tools share it. |
| `VisualAutomationWorkflowValidator` | The graph, value and record rules of a visual automation workflow. The save request and the activation share it. |
| `VisualAutomationConditionRules` | The field rules of the engagement, attribute and random split conditions. `conditionRules.ts` copies them for the browser check. |
| `VisualAutomationLinkTriggerRules` | The save rules of the `link_clicked` trigger and its `link_name`. `linkTrigger.ts` copies them for the browser check. |
| `LinkNameCatalog` | The link names in the email content of the client, for the automation forms and the MCP tools. |
| `VisualAutomationEmailRules` | The save and activation rules of the `send_email` node. `emailNode.ts` copies the activation rules for a hint on the node card. |
| `VisualAutomationGoalRules` | The save rules of the goals and the exit conditions of a visual automation. `goalRules.ts` copies them for the browser check. |
| `VisualAutomationUtmParameters` | The UTM parameters of the email of a `send_email` node. `NewsletterMail` adds them to the links. |
| `ContentVariables`, `DetectsTemplateVariables`, `ReplacesTemplateVariables`, `ReplacesBlockVariables` | The `{{ variable }}` placeholders and the blocks in email content. |
| `ContentSlot`, `DefaultTemplateContent` | The `{{ content }}` slot of an email template, and the default template. |
| `NamedLink` | Reads the `data-bm-link` name of a link, and changes it to an SES link tag at send time. |
| `HtmlToText`, `Preheader`, `QueryStringJoiner` | The plain-text part, the preview text and the links that follow a placeholder. |
| `Filters\FilterSchema` | The operators of each audience filter category. |
| `AudienceUsage`, `TagUsage`, `EmailIdentityUsage` | Find the campaigns and automations that use a list, a topic, a tag or an identity. |
| `PreviousUrlSignature` | Accepts the signed URLs of a previous `APP_URL`. |
| `SpreadsheetCell` | Makes a value safe for one cell of a CSV export. |
| `Webhooks\WebhookSignature` | Signs the outgoing webhooks. |
| `Webhooks\VisualAutomationWebhookSecret` | Makes the signing secret of the webhook actions of one visual automation from the app key. |
| `OpenApi\DocumentsErrorResponses` | Adds the error responses that Scramble cannot read from the code. |
| `TenantOrphans` | Finds the rows with no client, for `tenancy:orphans`. |

---

## Instance Setup

A new instance has no user. The first person to open it creates the owner account.

- `App\Support\InstanceSetup` makes the setup token from `APP_KEY` with HMAC-SHA256. The instance stores no token.
- `RedirectToSetup` sends `GET /`, `GET /login` and each `/register` request to `/setup` while the `users` table is empty.
- `SetupController` shows the form only with the correct token. Without the token, the page shows how to find the setup URL: `docker logs byomailer`, `docker compose logs web` or `php artisan byomailer:setup-url`. The operator can paste the token or the full URL.
- After the first user exists, `GET /setup` redirects to `/login` with a message, and `POST /setup` returns 404.
- `CreateInstanceOwner` takes a cache lock and checks the `users` table again in the transaction. Two requests cannot create two owners.

`php artisan byomailer:install` creates the owner from the command line. `--prepare` only creates the `public/storage` link. `--promote=<email>` makes an existing user an owner.

The owner gets a new client, the team role `admin`, a verified email and `is_owner`.

---

## Sending Email

### SES setup of an account

The dashboard shows the SES steps first (`resources/js/components/dashboard/SesSetupSteps.vue`). The steps are in this order:

1. Create the SES event queue.
2. Connect the AWS account.
3. Verify a sending domain.
4. Leave the SES sandbox.

The queue step is first because the AWS connection subscribes the SNS topic of the account to the SQS queue of the instance. Without `SES_EVENTS_SQS_QUEUE_ARN`, the connection fails.

The `sesSetup` prop of `DashboardController` has three keys:

- `sandbox`: true while SES is in the sandbox. It is null before the AWS connection.
- `eventsConfigured`: true when `services.sqs_ses_events.queue_url` and `services.sqs_ses_events.queue_arn` both have a value.
- `canConfigureEvents`: true for the owner (`$user->isOwner()`).

The owner sees the queue step with a link to the SES events guide. While the queue is missing, a user who is not the owner sees a queue step that says "Ask the owner of this instance". When the queue exists, that user sees no queue step.

When a user connects AWS, `AwsOnboardingController` does these steps in the AWS account of the user:

1. It validates the key with `AwsCredentialValidator`.
2. It creates an SNS topic for the events of the account.
3. It subscribes the SQS queue of the instance (`SES_EVENTS_SQS_QUEUE_ARN`) to the topic.
4. It creates the SES tenant `byomailer` with a standard reputation policy.
5. It saves the credential with `SaveSesCredential` and reads the SES quota.

If step 3 or step 4 fails, the controller deletes the new topic.

`EmailIdentityProvisioningService` registers a sending domain. It creates the SES domain identity, the MAIL FROM domain and a configuration set for the identity. Then it links the identity and the configuration set to the tenant. The configuration set publishes the SES events to the SNS topic. Open and click events go to the topic only when tracking is on.

### Send rules

- Send each campaign email through `UserMailerFactory::mailerFor($user)` or `NewsletterTransport`. Do not use `Mail::to()` for campaign email.
- Gate each send path with `EmailSendingGate::evaluate()`.
- Run `SendableContentCheck::problems()` before a newsletter or a step goes live. Show `warnings()` to the user. The warnings never block a send.
- If `MAIL_USE_SES_API` is false, the campaign email goes through the default mailer of the instance.

Newsletter chunks and sequence mails go through the `ses-sending` rate limiter. It uses Redis (`RateLimitedWithRedis`) and follows the max send rate of the SES account of each user.

### Newsletters

1. `contact-mails:send-due-newsletters` runs each minute. It claims each due newsletter with a conditional update from `scheduled` to `queued`.
2. `DispatchNewsletterBatchJob` starts a job batch with one `SendNewsletterJob`.
3. `SendNewsletterJob` creates the SES templates and adds one `SendNewsletterChunkJob` for each group of contacts. A retry continues after `last_dispatched_contact_id`.
4. Each chunk writes its `contact_mails` rows and calls SES `SendBulkEmail`.
5. When all jobs ran, the batch sets the final status, fires `NewsletterSent` and deletes the SES templates.

An A/B test sends variant A and variant B to two halves of the audience. The status is then `ab_testing`. `PickAbTestWinner` records the winner, sends no email and fires `newsletter.sent`.

The newsletter list (`GET /newsletters`) gets one `NewsletterSummaryResource` for each newsletter. This resource has no body and no metrics. The metrics come after the list, in the deferred prop `metrics`, with the newsletter id as the key.

`NewsletterListMetrics` makes this prop. An old newsletter is `sent` or `failed`, and its send ended more than 7 days ago. The cache keeps the metrics of the old newsletters for 24 hours for each client. The metrics of the other newsletters are live.

The API list (`GET /api/v1/newsletters`) reads the ids of one page first. Then it counts the mails of the newsletters on that page only. Its metrics are always live.

### Sequences

When a contact joins a sequence, `ScheduleFirstSequenceStep` creates the first contact mail with a `scheduled_at` time. `contact-mails:send-due-sequence-steps` runs each minute and claims the due rows. `SendSequenceContactMailJob` sends them. When SES reports the delivery, `ProcessSesEventJob` asks `SequenceStepScheduler` to schedule the next step.

A sequence sends only through its live steps. A contact who does not match the step filters skips that step. A contact who no longer matches the sequence filters leaves the sequence.

#### Sequence statistics

`SequenceAnalyticsService::pageStats()` gives all the numbers of the sequence page. It reads `contact_mails` two times, for any number of steps:

- One query groups the mails by step. A contact has one mail for each step (`contact_mailable_unique`), so the count of mails is also the count of contacts of that step.
- One query groups the mails by contact and finds the last step that each contact reached. The sequence totals need it, because one contact gets the mails of many steps.

The page loads `stats` and `statusImpact` with `Inertia::defer`. The first response does not read `contact_mails`, so a prefetch from a sequence card does not start these queries.

### Opt-in

If a list has `opt_in_enabled`, `SendOptInEmailJob` sends the opt-in email of the list. The contact confirms with a POST to `/opt-in/{contactMail}`. Mail scanners open each GET link, so the GET only shows the page.

---

## SES Events

SES sends each event (send, delivery, open, click, bounce, complaint, reject, rendering failure) to the SNS topic of the account. All topics send to one SQS queue of the instance.

1. `ses-events:poll` is a long-running process. It reads the queue with long polling and dispatches `ProcessSesEventJob` for each message. Then it deletes the message.
2. `ProcessSesEventJob` runs on the `ses-events` queue. It finds the clients that own the topic, and looks for the contact mail in those clients only.
3. The job updates the contact mail. A status never moves back, and a terminal event always wins.

Each event runs in one transaction. `ContactMail::lockWithContact()` locks the contact row first, then the mail row, and reads both again. So the events of one contact run one after the other, and a status comes from the current row. After a deadlock, the transaction runs again, 3 times at most. The Laravel events of the transaction start after the commit, so a retry does not send them two times.

A transaction that changes the mails of one contact must lock the contact first. `SequenceStepScheduler::exitSequence` and the skip of a step in `SendSequenceContactMailJob` use the same order. A `catch` block in such a transaction must throw a deadlock error again, because the database has already rolled back the transaction.

The job also does these steps:

- A hard bounce or a complaint unsubscribes the contact and adds a `BlacklistedEmail` row.
- Three soft bounces in a row (`SOFT_BOUNCE_LIMIT`) suppress the contact. A delivery resets the count.
- A click adds a `ContactMailClick` row and moves `last_engaged_at` forward. The row keeps the link name from `click.linkTags`, the user agent and the IP address. An open is not engagement, because Apple Mail Privacy Protection fakes opens.
- An open stores the IP address, the user agent and the location from `GeoIpService`.

The poll command needs `PLATFORM_AWS_ACCESS_KEY_ID`, `PLATFORM_AWS_SECRET_ACCESS_KEY`, `PLATFORM_AWS_REGION` and `SES_EVENTS_SQS_QUEUE_URL` (`config/services.php`, key `sqs_ses_events`).

An older HTTP path also exists. SNS can post to `POST /webhooks/ses` (`SesWebhookController`). The controller accepts a message only one time. AWS must sign the message, it must come from a known topic, and it must be less than 24 hours old. `ses-events:migrate-to-sqs` moves old HTTP subscriptions to SQS.

### Named links and the link report

A link can have a name in the `data-bm-link` attribute, for example `<a href="..." data-bm-link="black-friday">`. The **Link name** field of the editor link dialog sets it. `NamedLink::normalize()` keeps lowercase letters, digits and dashes, and 100 characters at most.

At send time, `NamedLink::toSesTags()` changes the attribute to `ses:tags="bm_link:<name>;"`. It changes only `<a>` tags. Both send paths call it after the UTM pass and after `EmailHtmlCleaner`: `NewsletterMail` (sequence steps, `send_email` steps of visual automations and test emails) and the bulk template of `SesBulkEmailService` (newsletters). SES returns the tag in `click.linkTags` of the Click event, and `ProcessSesEventJob` stores it in `contact_mail_clicks.link_name`.

`LinkClickReport` groups the clicks of one newsletter or one sequence step:

- A named link groups by its name. So a change of the URL or of the UTM parameters does not split the clicks.
- Any other link groups by its URL without the `utm_*` parameters and without the fragment.
- Each contact has its own unsubscribe, preferences and opt-in URL. The clicks on one of these pages are in one row.

The report reads the clicks through a join on `contact_mails` with the `client_id`, the `mailable_type` and the `mailable_id`, so `contact_mails_client_mailable_index` bounds the read. It groups the rows in PHP, because MySQL groups a `TEXT` column by a prefix only. The newsletter page and the step contacts page show the report as a deferred prop. A select on a link filters the recipients. The API (`/links` and `/links/contacts` of a newsletter and of a step) and the MCP `link-clicks-tool` give the same data.

Only emails that are sent after a link gets a name carry the name. Link scanners (for example Microsoft Safe Links) also click, and no bot filter exists yet.

#### The "Link clicked" trigger

A new click on a named link calls `Contact::clickedLink()`. A duplicate SQS message adds no click row, so it starts nothing. The method dispatches `ContactClickedLink` only when the client has a live `link_clicked` automation or a live visual automation. The event waits for the commit of the SES event job. Two queued listeners set the tenant of the contact themselves:

- `RunAutomationsForClickedLink` runs the live simple automations whose condition value is the link name.
- `EnrollVisualAutomationsForClickedLink` enrolls the contact through the first `link_clicked` trigger, in node order, whose `link_name` matches. The re-entry setting decides if a second click enrolls the contact again.

The visual trigger keeps the name in `data.link_name`, because `data.value` holds a record id for the other node kinds. `VisualAutomationLinkTriggerRules` holds the save rules: the trigger needs a name with a letter or a digit (100 characters at most), and no other node kind can have a `link_name`. The match compares the normalized names, so "Black Friday" matches `black-friday`. A link name is not a record, so no delete guard applies. `LinkNameCatalog` lists the link names in the email content of the client for the forms and the MCP tools. It reads `messages` with `ClientScope` and keeps the result for 60 seconds.

---

## Tracking and Custom Domains

Each email identity has its own open and click tracking flags. SES does the tracking through the configuration set of the identity.

A **custom tracking domain** replaces the SES tracking host in links and in the open pixel:

1. The domain owner adds a CNAME record to `r.<region>.awstrack.me` with the Cloudflare proxy on. Cloudflare serves the certificate, because SES has none for the domain.
2. `email-identities:check-tracking-domain-dns` runs every 30 minutes. It dispatches `VerifyTrackingDomainJob` for each domain that is not verified.
3. `TrackingDomainVerifier` uses `SesTrackingProbe` to open the domain over HTTPS. SES sends its region in a header. If the region is the region of the credential, the verifier sets the domain in the SES tracking options.

An install can also run a Caddy proxy with on-demand TLS, for domains with no CDN (`deploy/tracking-proxy/Caddyfile`):

1. The domain owner points an A record to `TRACKING_PROXY_IP`. The verifier then uses the proxy and does not use the probe.
2. Caddy calls `GET /tls/ask` with `TRACKING_PROXY_ASK_TOKEN`. The endpoint answers 200 only for a verified domain, or for a domain that the verifier activates now.

A **custom link domain** serves the unsubscribe and preference links of an identity, for example `links.example.com`:

1. The domain owner points a CNAME to the Cloudflare for SaaS target (`CLOUDFLARE_CNAME_TARGET`).
2. `CloudflareClient` creates a custom hostname and stores `cf_custom_hostname_id`.
3. `email-identities:check-link-domain` runs every 30 minutes. `LinkDomainVerifier` marks the domain verified when Cloudflare issued the certificate.

`RestrictHostToLinkRoutes` runs first on each request. On the host of `APP_URL`, it allows all routes. On a verified link domain, it allows only `unsubscribe/*`, `one-click-unsubscribe/*`, `resubscribe/*`, `preferences/*`, `opt-in/*` and `build/*`. On any other host, it returns 404. `/up` is open on each host.

If you add a route that a contact opens from an email, add its path to `RestrictHostToLinkRoutes::ALLOWED_PATHS`. Build its URL with the host from `ContactMail::linkDomainHost()`.

---

## Automations

An **automation** has one condition and a list of actions (`App\Support\AutomationDefinition`):

- Conditions: `contact_added_to_list`, `removed_from_list`, `tag_added`, `removed_tag`, `added_to_sequence`, `sequence_finished`, `attribute_changed`, `link_clicked`. A `link_clicked` condition stores the link name in its normalized form in `value`.
- Actions: `add_tag`, `add_list`, `remove_tag`, `remove_list`, `add_sequence`.

The `RunAutomationsFor*` listeners dispatch `RunAutomationForContactJob` for the automations that match the event. A new automation is paused. An automation can go live only when its target sequences are live.

A **visual automation** stores a workflow graph in `workflow` (JSON). Its nodes are triggers, actions, delays and conditions. The `EnrollVisualAutomationsFor*` listeners enroll contacts. `visual-automations:process` runs each minute and dispatches `ProcessVisualAutomationEnrollmentJob` for each enrollment with due steps. `VisualAutomationEngine` processes each step.

A trigger starts on a list, tag or sequence event. Five more trigger types exist: `attribute_changed` (a custom attribute changed, with an optional `attribute_key`), `contact_subscribed` (a new subscriber), `contact_resubscribed` (an unsubscribed contact subscribed again), `api` (an API call) and `link_clicked` (a click on a named link, with a required `link_name`). A workflow has 1 to 5 triggers. Each trigger is an entry point with its own path. `VisualAutomation::matchingTrigger()` returns the first trigger, in node order, that matches the event. The contact starts only at the steps after that trigger. A contact has at most one active enrollment in each automation, so a second matching trigger does not enroll it again while it is in the automation. The re-entry setting decides if the contact can enter again after it leaves. A `start_automation` action enrolls the contact through the first trigger of the target. `POST /api/v1/visual-automations/{id}/trigger` enrolls one contact, by `contact_id` or exact `email`, through the first `api` trigger of a live automation. If the contact is in the automation, or the re-entry setting stops a new enrollment, the response is 200 with `enrolled: false` and the newest enrollment of the contact.

The engine enrolls a contact only in a live automation of the same client, and only when the contact is subscribed. One run processes the pending steps until a delay, a sequence wait, or the end of the workflow stops it. A delay step waits until `wait_until`. An `add_sequence` step waits until the contact finishes the sequence. The `ContactSequenceFinished` listener advances that step at once. As a safety net, the cron polls the step again after `next_check_at`, one hour later plus a random delay of up to 10 minutes. If the node names no sequence, the step advances. If the tag, list, or sequence of an action no longer exists, the engine skips the action and continues the workflow. The engine also limits a delay to one year, because an old workflow can hold a longer delay. Before a worker runs a pending step, it moves the step to `processing` in one UPDATE. Two workers on the same enrollment then cannot run the same step two times. If the step fails, it goes back to `pending`. If a worker dies while a step is in `processing`, the next cron run after 15 minutes sets the step back to `pending`.

A visual automation workflow has 1 to 5 triggers and at most 200 nodes and 200 edges. Each node has at most one incoming edge, and the graph has no cycle, because the engine does not join two paths. An edge from a condition starts at its `yes` or `no` branch. Each action and condition points to a tag, a list, a topic, a sequence, a segment or another visual automation of the account. The `unsubscribe_contact`, `exit_automation`, `webhook` and `set_attribute` actions, the `attribute` condition and the `random_split` condition have no value. A `send_email` action points to its email. A draft can have no email yet, and the activation needs it. For `opened_email` and `clicked_email`, the sequence is optional. A trigger with no value starts for each record. A delay is one year at most. A live visual automation cannot be saved. Pause it first. The activation checks the stored workflow again: the same rules, a first step after each trigger, and live target sequences. A tag, a list or a topic that an automation uses cannot be deleted. A visual automation that another visual automation starts cannot be deleted. The REST API delete answers 422 with that refusal. The dashboard, the REST API (`/api/v1/visual-automations`) and the MCP tools save with the same rules and change the status through `VisualAutomationStatusService`. They also read and write `reentry` and `reentry_wait_days`. A field that a request does not send keeps its stored value. On an update, the id of the automation stops a `start_automation` step that starts its own automation. `enrollments_count` (in the dashboard, the REST API and the reports) and the MCP `enrolled_count` count distinct contacts, because re-entry gives a contact more than one enrollment. The scope `VisualAutomation::withEnrolledContactsCount()` adds this count. The index on `(visual_automation_id, contact_id)` serves it.

The actions of a visual automation:

- `add_tag`, `remove_tag`, `add_list`, `remove_list`, `add_sequence` and `remove_from_sequence` take the id of a tag, a list or a sequence. `remove_from_sequence` calls `SequenceStepScheduler::exitSequence`. The pending mails of the sequence become `skipped` with the reason `removed_by_automation`, and the "sequence finished" automations run.
- `set_attribute` sets the custom attribute `attribute_key` to the string `attribute_value` through `ContactMembership`, so `ContactAttributesChanged` fires. The name follows the rules of a custom attribute: 1 to 255 characters, and not `name` or `email`. The value has 1 to 255 characters.
- `webhook` posts a JSON body to `url`: the event `visual_automation.webhook`, the automation id and name, the node id, the contact (id, uuid, email, name and attributes) and `occurred_at`. The URL must be https and must resolve to a public IP. `SsrfGuard` checks it at the save, at the activation and before each attempt. `SendVisualAutomationWebhookJob` runs on the `webhooks` queue with 3 attempts. It signs the body like the endpoint webhooks, with the secret of `VisualAutomationWebhookSecret`. The builder can copy that secret. The step is complete when the job is queued, so a failed delivery does not stop the workflow. The job logs a failure with a fixed reason: `blocked_address`, `http_status`, `timeout`, `connection_failed` or `unexpected_error`.
- `exit_automation` ends the enrollment at once. The open steps of the enrollment become `skipped`.
- `start_automation` enrolls the contact in another visual automation of the same client (`value`). A step cannot start its own automation. If the target is not live, the engine skips the step and logs a warning. The re-entry setting of the target decides if an earlier enrollment stops the new one. If the contact entered the target in the last 10 minutes (`VisualAutomationEngine::START_AUTOMATION_GUARD_MINUTES`), the engine skips the step and logs a warning. Re-entry `after_exit` with no wait lets a contact enter again at once, so this guard stops two automations that start each other. Each enrollment also has a `start_depth`. An enrollment from a trigger has depth 0. An enrollment from a `start_automation` step has the depth of the source enrollment plus 1. If the new depth is above `VisualAutomationEngine::MAX_START_DEPTH` (5), the engine skips the step, logs a warning and continues the workflow. A loop with waits of more than 10 minutes then stops after 5 starts. A new trigger enrollment starts again at depth 0.
- `unsubscribe_contact` unsubscribes the contact and ends the enrollment.
- `send_email` sends one email to the contact. See "The send_email action" below.

### The send_email action

The email of a `send_email` node is a **VisualAutomationEmail** with a **Message**. The node keeps the id of the email in `value`. The email belongs to one client, one automation and one node (`node_id`). A save refuses an email of another client, another automation or another node. A new automation has no id, so its `send_email` nodes cannot have an email until the first save. The dashboard (`PUT /visual-automations/{id}/emails/{nodeId}`), the REST API (`PUT /api/v1/visual-automations/{id}/emails/{nodeId}`) and the MCP tool `save-visual-automation-email` create or change the email through `SaveVisualAutomationEmail`. That action locks the automation row and refuses a live automation, like a save of the workflow. Before the automation goes live, `VisualAutomationEmailRules` needs an email, a subject, content and a verified sender of the client. A live automation keeps its sender: `EmailIdentityUsage` refuses the delete of the identity. The delete of an automation also deletes the messages of its emails.

`VisualAutomationEmailSender` sends the email. The mail row (`contact_mails`) has the contact step as its mailable (`mailable_type` is `VisualAutomationContactStep`) and the message of the email as `message_id`. The unique index on `(contact_id, mailable_type, mailable_id)` allows one mail for each enrollment and node. A step that runs again finds its row and does not send a second email. A contact that enters again gets a new enrollment and new steps, so it gets the email again.

The send uses the rules of a sequence mail. `EmailSendingGate::evaluate()`, the suppression list, the unsubscribe and sunset checks and the SES send permission can stop it. `UserMailerFactory::mailerFor()` sends `NewsletterMail` through the SES account of the owner of the automation. The mailable adds `unsubscribe_url`, `preferences_url` and the one-click `List-Unsubscribe` header on the custom link domain of the sender. The HTML links get UTM parameters with the sequence rules (`VisualAutomationUtmParameters`): `utm_medium` is `mail`, `utm_source` is the slug of the subject, `utm_campaign` is the slug of the automation name, and `utm_content` is the id of the `send_email` node. A link that sets a UTM parameter keeps its value. The unsubscribe, preferences and signed links get no parameters. A test copy gets the same parameters. A limiter keeps the automation emails of one user under the SES max send rate.

The outcome of the step:

- Sent: the step is complete, and the workflow continues.
- Failed: the mail row is `failed` with a fixed `failure_reason`, and the enrollment ends. A failed sequence mail also stops the sequence for the contact. The reasons are the gate reasons, `blacklisted`, `unsubscribed`, `sunset`, `ses_permission_missing`, `message_rejected`, `send_interrupted` and `send_failed`. The log has the detail of the error.
- No email: the node has no email, message or sender. The engine skips the step with a warning, and the workflow continues.
- Temporary problem: SES throttling, an SES server error, a connection error or the send limiter. The mail row stays `pending`, and the step waits `VisualAutomationEngine::EMAIL_RETRY_MINUTES`. Then the step is pending again and sends.

The sender writes `reserved_at` on the mail row before the SES call. If a worker stops during the call, the row keeps the mark. When the stale step runs again, the sender does not send again, because SES can have accepted the first email. The row then fails with `send_interrupted`. The SES events find the row by `contact_mail_uuid`, like the other mails. `VisualAutomationEmailStats` counts distinct contacts for each node from the timestamp columns of the rows. The builder shows the numbers on the node card, and the report of the automation shows a table of the email steps. `GET /api/v1/visual-automations/{id}/emails` and the MCP tool `visual-automation-emails` return them too.

A condition sends each contact to its `yes` or its `no` branch. The membership conditions check a tag, a list, a topic or a sequence. `VisualAutomationConditionEvaluator` evaluates the other conditions:

- `opened_email` and `clicked_email` check `contact_mails.opened_at` or `clicked_at` in the last `days` days (1 to 365). With a sequence in `value`, only the mails of that sequence count. With no sequence, each mail to the contact counts, for example a newsletter, a sequence email or an automation email. The MCP step summary says this in words, for example "Did the contact open any email in the last 7 days?". The query reads only the mails of the contact and its client.
- `attribute` compares the custom attribute `attribute_key` with `attribute_value` (`ContactAttributeCondition`). A missing, null or blank attribute is "not set". Only `not_equals` and `is_not_set` match it. Text comparisons ignore case. The comparison is numeric only when both sides are numbers. The name has only letters, numbers, spaces, dots, dashes and underscores. The value has at most 1000 characters. The `attribute_key` and `attribute_value` fields have one field rule for all node types, and `VisualAutomationWorkflowValidator` adds the rules of each node type. Only the `set_attribute` action, the `attribute` condition and the `attribute_changed` trigger can have an `attribute_key`. For the trigger, the name is optional and has at most 255 characters.
- `in_segment` and `not_in_segment` apply the filters of the saved segment to the contact. If the segment is missing, belongs to another client, or has a filter that the app cannot read, both conditions are false (`ContactFilterService::canReadFilters`). An archived segment still works.
- `random_split` sends `percent` (1 to 99) of the contacts to `yes`. The bucket is a hash of the enrollment id and the node id (`VisualAutomationSplit`), so a step that runs again takes the same branch.

`AudienceUsage::ofSegment` finds the newsletters, sequences and visual automations that use a segment. The app has no segment delete yet. A future delete must check it.

The re-entry setting of a visual automation controls if a contact can enter it again. `VisualAutomationReentry` holds the rules and the check. `reentry` is `never` (the default) or `after_exit`. With `never`, any earlier enrollment of the contact stops a new enrollment. With `after_exit`, only an active enrollment stops it. `reentry_wait_days` (0 to 365, or null for 0) is the minimum number of days since the newest `completed_at` of the contact. A save of `never` clears the wait.

A contact has at most one active enrollment in an automation. `active_contact_id` holds the contact id while the enrollment is active, and is NULL after it ends. The unique index on `(visual_automation_id, active_contact_id)` refuses a second active enrollment, also when two workers enroll at the same time. A `saving` hook on `VisualAutomationEnrollment` sets the column from `status`, so each end path clears it: completion, cancel and the unsubscribe action. The cancel path ends the enrollment with one conditional UPDATE (`status = 'active'`) that also clears the column. When two workers end the same enrollment, only the first one sets `completed_at` and `exit_reason`. Ended enrollments stay as history, and each enrollment has its own steps. The contacts page shows each contact one time with the status of its newest enrollment, and its counts are counts of contacts.

A visual automation can have goals and exit conditions in `workflow.goals` and `workflow.exit_conditions`. Each list holds up to 10 rules. A rule has a `type` (`has_tag`, `in_list`, `subscribed_to_topic` or `in_sequence`) and a `value` (the record id). `VisualAutomationGoalRules` holds the save rules, and the validator adds them to the workflow rules. So the dashboard, the REST API, the MCP tools and the activation check use the same rules. Each record must belong to the client. `VisualAutomationWorkflowValidator::steps()` returns the rules with the nodes, so `AudienceUsage` refuses the delete of a tag, a list or a topic that a rule uses.

`VisualAutomationGoalChecker` runs the check. Each rule is an EXISTS lookup on the pivot table of the contact (`contact_tag`, `contact_list`, `contact_topic` with no `unsubscribed_at`, or `contact_sequence`). The engine checks the rules before each run of an enrollment and before each pending step, after the unsubscribe check. So an action that reaches a goal stops the next step, and a contact that already meets a rule when it enters leaves before the first step. A contact in a delay or in a sequence wait has no due step. So `findProcessableEnrollmentIds()` also returns the active enrollments of live automations whose contact meets a rule, and the cron dispatches them. A goal wins over an exit condition. The engine ends the enrollment like an unsubscribe: it skips the open steps (pending, processing and waiting) and sets `exit_reason` to `goal` or `exit_condition`. Other ends leave `exit_reason` NULL. The re-entry setting then applies as after any other end. A rule with an unknown type or no id never matches. The contacts page counts and filters the contacts that converted (a goal) and that exited (an exit condition). Each count is a count of contacts.

---

## Routing Architecture

### Web routes (`routes/web.php`, `routes/settings.php`)

| Area | Routes | Controller |
|------|--------|------------|
| Setup | `GET/POST /setup` | SetupController |
| Dashboard | `GET /dashboard`, `GET /reputation` | DashboardController, ReputationController |
| Contacts | CRUD, import, export, tags, lists, attributes, sequence enrollment | ContactController and its helpers |
| Audiences | `/lists`, `/segments`, `/tags`, `/attributes`, list topics | MailListController, SegmentController, TagController, TopicController |
| Content | `/email-templates`, `/blocks`, `/gallery/images`, `/editor/images` | EmailTemplateController, BlockController, GalleryImageController, EditorImageController |
| Newsletters | CRUD, content, variables, filters, preview, schedule, test mail, A/B winner, export | NewsletterController and its helpers |
| Sequences | CRUD, steps, status, filters, variables, test mail, contacts, export | SequenceController, SequenceStepController and their helpers |
| Automations | `/automations`, `/visual-automations` | AutomationController, VisualAutomationController |
| Projects | `/projects` | ProjectController |
| Logs | `/email-logs`, `/contact-mails/{contactMail}` | EmailLogController, ContactMailController |
| Onboarding | `/onboarding/aws` | Onboarding\AwsOnboardingController |
| Settings | profile, password, appearance, two-factor, identities, AWS credentials, API tokens, storage, webhooks, team | `app/Http/Controllers/Settings` |
| Invitations | `GET/POST /invites/{user:uuid}` | InviteController |
| Admin (owner only) | `/admin/users`, `/admin/settings` | Admin\UserController, Admin\UserDeactivationController, Admin\SettingsController |
| Documentation | `/documentation`, `/documentation/api/*`, `/documentation/guides/*`, `/documentation/postman`, `/documentation/openapi`, `/byomailer-docs.md` | Documentation*Controller |

The dashboard pages are Inertia pages in `resources/js/pages`. Wayfinder makes the route helpers in `resources/js/actions`, `resources/js/routes` and `resources/js/wayfinder`. Git ignores these folders.

### Dashboard statistics

The first response of `GET /dashboard` reads no row of `contact_mails`. `DashboardController` sends the statistics in the deferred prop `stats`. The cache keeps them for 60 seconds for each client.

- One query on `contact_mails_client_sent_at_index` counts the mails. It starts on the first day of the month or 5 days before the 7-day window, whichever is earlier. A delivery or a bounce that comes after this margin is not in the count.
- The query has an index hint. `delivered_at` is not in the index, so without the hint MySQL reads each mail of the client.
- The number of unsubscribes counts the contacts that unsubscribed themselves (`contacts.unsubscribed_by_contact`). It does not include the contacts that a user or the app unsubscribed, for example after a hard bounce. The contact growth chart counts all of them.
- `Newsletter::scopeWithMetricsCounts()` counts the mails of the five latest newsletters with one query.

### REST API (`routes/api.php`, under `/api/v1`)

Each route takes a Sanctum token (`auth:sanctum`), `EnforceAccessLevel` and the `api` rate limiter (`API_RATE_LIMIT` requests each minute, default 300). The resources are contacts, tags, lists, list contacts, topics, blocks, email identities (read only), email templates (read only), newsletters (with the link report), email logs, projects, sequences (read, stats, variables, step filters, step link report), webhook endpoints and visual automations (create, read, update, delete, status, and the emails of the `send_email` steps).

A request to `/api/<path>` without `v1` gets a 308 redirect to `/api/v1/<path>`. The API and the MCP server always answer errors with JSON. A missing record gets a 404 that names the record, for example "No list with ID 5 exists in this account."

Scramble makes the OpenAPI document from the controllers, the FormRequests and the resources. `composer api-docs` writes `docs/api/openapi.yaml`, `public/docs/openapi.json` and the Postman files. `/docs/api` shows the Scramble UI. CI fails when the committed files are not current. Read the "API changes" section of `CONTRIBUTING.md`.

### MCP server (`routes/ai.php`)

`/mcp` serves `App\Mcp\Servers\ByoMailerServer` with the tools in `app/Mcp/Tools`. It takes a Sanctum token and the `mcp` rate limiter (60 requests each minute for each user).

`ByoMailerServer::createContext()` lists only the tools that the user and the token can use. A tool without the `IsReadOnly` annotation needs write access. A tool that changes a live record (a scheduled newsletter, a live sequence, a live step or a live automation) needs a second call with `confirm_live` set to true. The visual automation tools cannot change a live visual automation. Pause it first with `set-visual-automation-status`, which uses the same preview and `confirm_live` calls. `VisualAutomationWorkflowCatalog` reads the node types and their data fields from the rules of `VisualAutomationWorkflowValidator`, so a new node type shows in `view-visual-automation-options` with no change to the tools. `VisualAutomationNodeSummary` describes each node in plain words for `visual-automation-details`. The traits in `app/Mcp/Concerns` hold the shared tool logic.

### Self-hosted runtime

`README.md` describes the one-container Docker image and the operator commands: `byomailer:status`, `byomailer:doctor`, `byomailer:token:create`, `byomailer:token:list`, `byomailer:token:revoke`, `byomailer:mcp:connect`, and the `InstanceAdminServer` MCP server over stdio. This file does not describe their internals.

### Public routes

- `/` sends a guest to `/login` and a logged-in user to `/dashboard`.
- The contact links: `/unsubscribe/{contactMail}`, `/one-click-unsubscribe/{contactMail}` (RFC 8058, no CSRF token), `/resubscribe/{contactMail}`, `/opt-in/{contactMail}` and `/preferences/{contactMail}` (signed). A GET only shows a page. A POST, PATCH or DELETE changes the data.
- The SES webhook: `POST /webhooks/ses`.
- The TLS ask endpoint: `GET /tls/ask`.
- The health check: `/up`.

### Error pages

`resources/views/errors/` has branded pages for 401, 403, 404, 419, 429, 500 and 503. `errors/layout.blade.php` loads no build assets and no outside fonts. The pages show also when the frontend build is missing.

---

## Middleware

| Middleware | Purpose |
|-----------|---------|
| `RestrictHostToLinkRoutes` | Runs first. Limits a custom link domain to the contact link routes. |
| `TrustProxies` | Reads the trusted proxies from `TRUSTED_PROXIES`. The default is the Cloudflare ranges. |
| `AddSecurityHeaders` | Refuses frames from other sites and MIME sniffing on each response. |
| `HandleAppearance`, `HandleInertiaRequests` | Share the appearance cookie and the Inertia props. |
| `RedirectToSetup` | Sends the entry pages to `/setup` while the instance has no user. |
| `LogoutDeactivatedUser` | Ends the session of a deactivated user. |
| `EnsureUserIsActive` | Refuses an archived user and a user with an open invitation. |
| `EnsureUserIsOwner` | Opens the admin area to the owner only. Everyone else gets 404. |
| `EnforceAccessLevel` | Refuses a write request from a Viewer or from a token without `write`. Refuses each request from a token without `read`. |
| `EnforceReadAccess` | The read check for a POST route that only reads data, for example the audience preview. |
| `SetTenantFromContactMailLink` | Runs a contact link route as the client of the mail in the link. |
| `ValidateSignatureWithPreviousUrls` (`signed`) | Also accepts signatures made on a URL in `app.previous_urls`. |

The web group also has `AuthenticateSession`, so a password change ends the other sessions. `AppServiceProvider` registers the rate limiters: `ses-sending`, `newsletter-test-mail`, `newsletter-preview`, `tls-ask`, `mcp`, `api` and `webhook-test-ping`.

---

## Authentication & Authorization

- **Fortify** handles registration, login, password reset, email verification and two-factor authentication.
- **Registration** follows `App\Support\Registration`. The mode is `open` or `invite_only`. The owner sets it in **Admin > Settings**. Without a stored value, `REGISTRATION_ENABLED` gives the mode. In invite-only mode, a registration returns 404.
- An open registration creates a new client. The new user has the team role `admin`.
- **Team roles** (`users.role`): an `admin` manages the team and the webhook endpoints. An `editor` can change data. A `viewer` can only read. An `invited` user has an open invitation (`invite_expires_at`).
- A team admin invites a person with `UserInviteMail`. The person accepts at `/invites/{user:uuid}`. A team admin can archive a member (`archived_at`).
- **The owner** (`users.is_owner`) runs the instance. Only the owner opens `/admin` and `/horizon`, and deactivates or reactivates users (`deactivated_at`). The owner and the team role `admin` are two different roles.
- **Inactive users**: the `active-eloquent` user provider (`ActiveUserProvider`) does not return a deactivated user. A Sanctum token of a deactivated, archived or invited user does not authenticate.
- **Sanctum** gives API tokens with the abilities `read` and `write`. Tokens made before the abilities existed have `*`.
- **Sending**: `EmailSendingGate` blocks all campaign email of a deactivated user.

---

## Webhooks

A client can register webhook endpoints. The events are `contact.subscribed`, `contact.unsubscribed`, `contact.resubscribed`, `newsletter.sent`, `sequence_step.sent` and `sequence.completed` (`App\Enums\WebhookEvent`).

- `WebhookEventListener` sends each event to `WebhookDispatcher`. The dispatcher creates a `WebhookDelivery` and dispatches `DeliverWebhookJob` on the `webhooks` queue.
- The job signs the body with the secret of the endpoint. The `X-Byomailer-Signature` header is `sha256=` plus the HMAC-SHA256 of `{timestamp}.{body}`. The timestamp is in `X-Byomailer-Timestamp`.
- The job makes 5 attempts, with waits of 60, 300, 900, 3600 and 7200 seconds. `SsrfGuard` refuses a private or local host.
- After `WEBHOOKS_DISABLE_AFTER_FAILURES` failures in a row (default 15), the endpoint becomes inactive with the reason `auto_failures`.
- `model:prune` removes deliveries that are older than `WEBHOOKS_DELIVERY_RETENTION_DAYS` (default 30).

---

## Media Storage

Spatie Media Library stores the uploaded images. The default disk is `MEDIA_DISK` (default `public`).

- **User**: the `gallery` collection (JPEG, PNG, GIF and WebP).
- **Editor images**: the email editor stores an image in `editor-images/` on the disk of the user.

A user can connect an S3 or R2 bucket in **Settings > Storage**. When the connection test passes (`is_verified`), `UserFilesystemManager` registers a disk for that user and the uploads go to the bucket. `Support\Media\UserPathGenerator` and `UserUrlGenerator` make the paths and the URLs.

---

## Scheduled Commands

`routes/console.php` has the schedule. The server runs `php artisan schedule:run` each minute, or `schedule:work`.

| Command | When |
|---------|------|
| `email-identities:refresh-dns-status` | Every 15 minutes |
| `email-identities:check-tracking-domain-dns` | Every 30 minutes |
| `email-identities:check-link-domain` | Every 30 minutes |
| `visual-automations:process` | Every minute |
| `contact-mails:send-due-newsletters` | Every minute |
| `contact-mails:send-due-sequence-steps` | Every minute |
| `ses:fetch-quota` | Hourly |
| `ses:sync-configuration-sets` | Hourly |
| `ses:enable-event-destinations` | Hourly |
| `ses:send-permission-alerts` | Hourly |
| `ses:send-sequence-blocked-digest` | Daily at 09:00 |
| `geoip:download` | Monday and Thursday at 03:00, only with `MAXMIND_LICENSE_KEY` |
| `contacts:apply-sunset` | Daily at 04:00 |
| `model:prune` (`WebhookDelivery`, `EmailLog`) | Daily. It deletes the email logs that are older than `EMAIL_LOG_RETENTION_DAYS` (default 90). With 0, it keeps all of them. |
| `queue:prune-failed --hours=720` | Daily at 05:00. It deletes the failed jobs that are older than 30 days. It does not run with the `null` and `dynamodb` failed job drivers. |
| `summary:send-weekly` | Hourly on Thursday, Friday and Saturday. It sends on Friday at 17:00 in the time zone of each account. |

`ses-events:poll` is not in the schedule. It is a long-running process, the same as a queue worker.

Other commands:

| Command | Job |
|---------|-----|
| `byomailer:install`, `byomailer:setup-url` | Create the owner, or print the setup URL. |
| `byomailer:user:list`, `byomailer:user:password` | List the users, or set a new password without email. |
| `byomailer:openapi`, `byomailer:postman`, `scramble:export` | Write the API documents. |
| `ses-events:migrate-to-sqs`, `ses:migrate-configuration-sets`, `ses:backfill-tenants` | Move old AWS setups to the current model. |
| `contacts:backfill-last-engaged`, `messages:resync-templates` | Backfill and rebuild data. |
| `email-identities:sync-hostname-origins` | Pin the Cloudflare custom hostnames to the origin server. |
| `tenancy:orphans` | List the rows with no client. |
| `byomailer:contacts:duplicates` | List the contacts that have the same email in a different letter case. |

---

## Tests

| Suite | Folder | Command |
|-------|--------|---------|
| PHPUnit (feature and unit) | `tests/Feature`, `tests/Unit` | `php artisan test --parallel` |
| Vitest (Vue and TypeScript) | `resources/js/**/*.test.ts` | `npm test` |
| Playwright (end to end) | `tests/e2e` | `npm run test:e2e` |
| Load tests (k6) | `tests/load` | Read `tests/load/README.md` |

`phpunit.xml` uses SQLite, the `sync` queue and the `array` cache. `tests/Concerns` has helpers for SES notifications and the SES send queue. Vitest uses `happy-dom`.

`.github/workflows/ci.yml` runs Pint, Larastan, `composer audit`, the PHP tests and the JavaScript tests. The JavaScript job also runs `npm run types` and `npm run lint:changed`.

---

## Key Patterns & Conventions

- **BelongsToClient trait**: Each resource model uses it. Read [Multi-Tenancy](#multi-tenancy).
- **HasUuid trait**: Creates the UUID of a model on creation. Public links use the UUID, for example `/unsubscribe/{contactMail}`.
- **HasProjects trait**: Gives `projects()` and `syncProjects()` to newsletters, sequences, automations and visual automations.
- **CountsPivotContacts trait**: Counts the contacts of a list, a tag, a topic or a sequence. It counts the pivot rows and does not read `contacts`. Use `withPivotContactsCount()`, not `withCount('contacts')`. A pivot row has the client of its contact, and it goes away when the contact is deleted.
- **ResolvesSegmentFilters trait**: A newsletter or a sequence reads its audience from its segment, or from its own filters.
- **Guarded = []**: Models allow mass assignment. FormRequests validate the input.
- **Enums for statuses and roles**: `app/Enums`, for example `NewsletterStatus`, `SequenceStatus`, `UserRole` and `SesEventType`.
- **One service for each status change**: The dashboard, the API and the MCP tools call the same service, for example `NewsletterScheduleService` and `SequenceStatusService`. They run the same checks.
- **Invokable controllers**: A non-CRUD action has its own invokable controller.
- **AWS calls in services**: Logic that calls AWS or Cloudflare stays in `app/Services`, not in a model.
