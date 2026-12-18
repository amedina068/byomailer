# Boot one QA instance

This file tells the director of the QA persona council how to boot and remove one isolated BYOMailer instance. Each persona gets its own instance.

## Requirements

- PHP 8.4 or later with the `pdo_sqlite` extension.
- `composer install` is done in the source checkout (`vendor/` exists).
- `jq`, `curl`, `flock`, `setsid` and `git` are on the `PATH`.
- Node 24 for the frontend build. If `mise` is installed, `up.sh` uses `mise env -s bash node@24`.
- No Docker, MySQL, Redis or queue worker is necessary.

## Boot

```bash
qa/up.sh <name> <port> [--source <path>] > instance.json
```

- `<name>`: 1 to 40 characters, `a-z`, `0-9` and `-`. For example, `qa-mobile`.
- `<port>`: a free TCP port from 1024 to 65535. For example, 18081.
- `--source <path>`: the checkout to boot. The default is the checkout that holds this `qa/` folder.

For a re-test of a fix, boot the fix worktree:

```bash
qa/up.sh qa-angry-retest 18091 --source /path/to/fix-worktree > instance.json
```

If the name exists or the port is in use, `up.sh` stops with exit code 65. It does not change the existing instance.

## What `up.sh` does

1. It builds the frontend assets in the source with `npm run build`, one time for each change. The build runs again only when `resources/`, `routes/`, `app/Http/`, `package-lock.json` or `vite.config.ts` changes. A lock stops two boots from building at the same time.
2. It makes the instance folder `${TMPDIR:-/tmp}/qa-council/byomailer/<name>/`. The code folders are symbolic links to the source. The instance has its own `.env`, `bootstrap/`, `public/` and `storage/`.
3. It writes the `.env` of the instance from `.env.example` plus fixed overrides. No value comes from the `.env` of the source.
4. It makes a new SQLite database and runs the migrations and `Database\Seeders\QaCouncilSeeder`.
5. It starts the PHP built-in server with 4 workers on `127.0.0.1:<port>`.
6. It starts a loop that sends due newsletters, sequence steps and automation steps one time each minute.
7. It waits for `GET /up`, then prints the instance facts as JSON on stdout.

All progress text goes to stderr and to `<instance>/boot.log`.

## The instance settings

| Setting | Value | Why |
|---|---|---|
| Database | SQLite file `<instance>/database.sqlite` | One database for each instance. |
| Mailer | `log`, with the SES API off | Each test send and newsletter send succeeds. No mail leaves the machine. |
| AWS endpoint | `http://aws-calls-are-blocked-in-qa.localhost:1` | Each AWS call fails at once. Nothing reaches SES. |
| Queue | `sync` | Jobs run in the request. No worker is necessary. |
| Cache | `file`, in the instance storage | The login rate limit works as in production. |
| Session | `file`, cookie `byomailer_qa_<name>_session` | Two instances in one browser do not share a session. |
| SSR | off | No Node process at run time. |
| `APP_DEBUG` | `false` | The personas see the real error pages, not stack traces. |
| `APP_ENV` | `qa` | The password rules are the short rules of a non-production instance. |

## The output contract

`up.sh` prints one JSON object on stdout. Exit code 0 means that the server answers on `/up`.

```json
{
  "name": "qa-smoke",
  "port": 18099,
  "url": "http://127.0.0.1:18099",
  "login_url": "http://127.0.0.1:18099/login",
  "api_base": "http://127.0.0.1:18099/api/v1",
  "api_docs_url": "http://127.0.0.1:18099/docs/api",
  "openapi_url": "http://127.0.0.1:18099/docs/api.json",
  "docs_url": "http://127.0.0.1:18099/documentation",
  "mcp_url": "http://127.0.0.1:18099/mcp",
  "accounts": [
    { "key": "owner.a", "org": "A", "org_name": "Acme Outdoors", "role": "owner", "name": "Olivia Owner", "email": "owner.a@example.com", "password": "<random>" },
    { "key": "editor.a", "org": "A", "org_name": "Acme Outdoors", "role": "editor", "name": "Eddie Editor", "email": "editor.a@example.com", "password": "<random>" },
    { "key": "viewer.a", "org": "A", "org_name": "Acme Outdoors", "role": "viewer", "name": "Vera Viewer", "email": "viewer.a@example.com", "password": "<random>" },
    { "key": "owner.b", "org": "B", "org_name": "Globex Labs", "role": "org_admin", "name": "Bruno Owner", "email": "owner.b@example.com", "password": "<random>" }
  ],
  "second_org_account": { "key": "owner.b", "email": "owner.b@example.com", "password": "<random>" },
  "api_tokens": {
    "owner_a": { "email": "owner.a@example.com", "abilities": ["read", "write"], "token": "<random>" },
    "editor_a": { "email": "editor.a@example.com", "abilities": ["read", "write"], "token": "<random>" },
    "viewer_a": { "email": "viewer.a@example.com", "abilities": ["read"], "token": "<random>" },
    "owner_b": { "email": "owner.b@example.com", "abilities": ["read", "write"], "token": "<random>" }
  },
  "records": {
    "org_a_list_ids": { "Customers": 1, "Newsletter": 2, "Beta program": 3 },
    "org_a_segment_id": 2,
    "org_a_newsletter_plain_id": 1,
    "org_a_newsletter_conditional_id": 2,
    "org_a_newsletter_legacy_tag_id": 3,
    "org_a_newsletter_sent_id": 4,
    "org_a_sequence_id": 1,
    "org_a_block_id": 1,
    "org_a_email_template_id": 4,
    "org_b_list_id": 4,
    "org_b_contact_id": 11,
    "org_b_newsletter_id": 5,
    "org_b_tag_id": 6
  },
  "mail": "The log mailer accepts each mail. ...",
  "source": "/path/to/checkout",
  "data_dir": "/tmp/qa-council/byomailer/qa-smoke",
  "boot_seconds": 2
}
```

- Each password and each API token is new for each instance.
- `second_org_account` is the account of org B. Give it to the permissions persona.
- `records` has the ids of the demo records. The ids are the same in each new instance.
- The text of each mail is in `<data_dir>/app/storage/logs/laravel.log`. The personas cannot read this file. The director can.

## Time and memory

| Item | Value |
|---|---|
| Boot time, assets already built | 2 to 5 seconds |
| Boot time with a frontend build | 10 to 70 seconds, one time for each change |
| Memory of one instance | about 90 MB proportional (PSS), up to 300 MB resident under browser load |
| Disk of one instance | about 1 MB, plus the log |

Seven instances at the same time need about 2 GB of free memory. You can boot them in parallel.

## Remove

```bash
qa/down.sh <name>     # stop one instance and delete its folder
qa/down.sh --all      # stop all instances and delete ${TMPDIR:-/tmp}/qa-council/byomailer
```

`down.sh` stops the server, its workers and the due-mail loop. Then it deletes the instance folder. If the instance does not exist, `down.sh` does nothing and exits with code 0.

If a boot fails, `up.sh` stops the processes and keeps only `<instance>/boot.log`. Read the log, then run `qa/down.sh <name>` before you boot again.

## Make sure that nothing stays

```bash
pgrep -af "[q]a-council/byomailer/" || echo "no process"
ls "${TMPDIR:-/tmp}/qa-council/byomailer" 2>/dev/null || echo "no folder"
(exec 3<>/dev/tcp/127.0.0.1/<port>) 2>/dev/null && echo "port in use" || echo "port free"
```
