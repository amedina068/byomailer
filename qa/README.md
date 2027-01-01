# QA app pack for BYOMailer

This folder is the app pack for the `qa-persona-council` skill. The personas test a running BYOMailer instance as black-box users. They get the instance URL, the accounts and `FEATURES.md`. They do not get the source code.

| File | Content |
|---|---|
| `FEATURES.md` | The feature catalog with numbered QA steps. Give a copy to each persona. |
| `BOOT.md` | How to boot and remove one instance, and the JSON that `up.sh` prints. |
| `up.sh` | Boots one isolated instance. |
| `down.sh` | Removes one instance, or all instances. |

The demo data comes from `database/seeders/QaCouncilSeeder.php`. Only `up.sh` runs it.

## Persona accounts

Each instance has four accounts in two organizations. The passwords are random for each instance. `up.sh` prints them.

| Key | Organization | Role | Use it for |
|---|---|---|---|
| `owner.a` | Acme Outdoors (org A) | Team admin and instance owner | The main account of each persona. It also opens `/admin`. |
| `editor.a` | Acme Outdoors (org A) | Editor | A teammate that can change content. |
| `viewer.a` | Acme Outdoors (org A) | Viewer | The low role. It can read but not change. |
| `owner.b` | Globex Labs (org B) | Team admin | The second organization, for cross-org tests. |

Give each persona all four accounts. The permissions persona needs `viewer.a` and `owner.b` most.

The API tokens in the JSON are for the same four users. `viewer_a` is a read-only token.

## Demo data in org A

- Tags: `vip`, `gold`, `Sales & Marketing`, `beta-tester`, `churn-risk`.
- Lists: Customers (topics "Product news" and "Tips & tricks"), Newsletter (topic "Weekly digest"), Beta program (double opt-in with an opt-in email).
- Custom attributes: `plan`, `country`, `signup_date`.
- 10 contacts. One contact is unsubscribed. One contact has no attributes.
- The contact of `owner.a` has the tag `vip` and `country` MX. The contact of `editor.a` has the tag `gold` and `country` US. `viewer.a` has no contact.
- Segments: "Pro customers in Mexico" (active) and "Old leads" (archived).
- Newsletters: "Spring update (plain)", "VIP launch (conditional sections)", "Old promo (legacy text)" and "Winter recap (sent)".
- Sequence "Onboarding" with two draft steps. Step 1 has a conditional section.
- Block `footer_signature` and email template "Acme branded wrapper".
- Sender "Acme News <news@example.com>", verified, with fake AWS keys.

Org B has one contact, the tag `vip`, the list "Globex customers" and the draft newsletter "Globex secret roadmap".

## Time to boot

- 2 to 5 seconds for each instance when the frontend assets are built.
- The first boot of a checkout, or a boot after a frontend change, adds a build of 10 to 70 seconds.
- About 90 MB of memory for each instance (proportional), up to 300 MB under browser load.

## Known limits

- **No real SES.** The log mailer accepts each mail, so each send "succeeds". No mail reaches an inbox. The personas cannot read the mail text. The director can read it in `<data_dir>/app/storage/logs/laravel.log`.
- **Per-contact content.** A persona sees what a contact gets only through the test-send report and through its own contact record. The contact mail page ("Messages sent", then "View") shows the message content as written, with all sections.
- **AWS pages.** Each call to AWS fails at once. Refresh buttons for the quota, the permissions, the identity status and the DNS checks show an error. "Add email identity" cannot finish. These errors are expected in this setup.
- **Dashboard setup card.** The "Connect Amazon SES" card shows 3 of 4 steps done, because the SES event queue does not exist.
- **Password reset and invitations.** The app sends these mails to the log. A persona cannot open the link.
- **Bounces, complaints and opens.** No SES event arrives, so the counts of new sends stay at "sent". The newsletter "Winter recap (sent)" has seeded opens and clicks.
- **Scheduled sends.** A loop sends due mail one time each minute. A newsletter scheduled for the next minute sends within about 2 minutes.
- **MCP.** The MCP server is reachable at `/mcp` with a Bearer API token. The instance-admin MCP server at `/mcp/admin` is off.
- **Password rules.** The instance is not production, so the password rules are shorter than in production.
- **Registration.** Public registration is off. New users join through a team invitation.
