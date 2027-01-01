# BYOMailer feature catalog for QA

BYOMailer is an email marketing app. A team sends newsletters and drip sequences to its contacts through its own Amazon SES account. This catalog tells you what each feature must do and how to test it.

## How to read this catalog

- Each feature has an id (F-01 to F-34), the role that uses it, the location, what it must do, and numbered QA steps.
- Each step gives the action, then the expected result after "Expected:".
- The account keys (`owner.a`, `editor.a`, `viewer.a`, `owner.b`) and their passwords are in your instance facts.
- `owner.a`, `editor.a` and `viewer.a` are in the organization "Acme Outdoors" (org A). `owner.b` is in "Globex Labs" (org B).
- The instance facts also list the API tokens and the ids of the demo records under `records`.
- Locations are paths on your instance URL. For example, `/contacts` means `<url>/contacts`.
- The features F-01 to F-12 are new. Test them first and in depth.

## Facts about this test instance

- No email reaches a real inbox. Each send succeeds, but you cannot read the email.
- To see who gets a conditional section, use the test-send report (F-06). A test send goes to the email address of the logged-in user, as a contact. The tags and attributes of that contact decide which sections show.
- The contact of `owner.a` has the tag `vip` and the attribute `country` = `MX`. The contact of `editor.a` has the tag `gold` and `country` = `US`.
- Pages that ask Amazon Web Services for live data show an error in this instance. This is expected. Do not report it.
- A scheduled send goes out within about 2 minutes after its time.

## Demo data in org A

| Item | Names |
|---|---|
| Tags | `vip`, `gold`, `Sales & Marketing`, `beta-tester`, `churn-risk` |
| Lists | Customers (topics "Product news", "Tips & tricks"), Newsletter (topic "Weekly digest"), Beta program (double opt-in) |
| Contact attributes | `plan` (free, pro, enterprise), `country` (MX, US, ES), `signup_date` (YYYY-MM-DD) |
| Contacts | 10 contacts at `example.com`. `hana.unsub@example.com` is unsubscribed. `gus.noattrs@example.com` has no attributes. |
| Segments | "Pro customers in Mexico" (active), "Old leads" (archived) |
| Newsletters | "Spring update (plain)", "VIP launch (conditional sections)", "Old promo (legacy text)", "Winter recap (sent)" |
| Sequence | "Onboarding", 2 draft steps. Step 1 has a section for `vip`. |
| Block | `footer_signature` |
| Email templates | "Default", "Acme branded wrapper" |
| Sender | Acme News <news@example.com> |

## Words in this catalog

- **Section** or **conditional section**: a part of an email that only some contacts see.
- **Condition**: the rule that says who sees a section.
- **Liquid**: a template language. A tag looks like `{% if plan == "pro" %}…{% endif %}`. An output looks like `{{ name }}`.
- **Editor**: the rich-text email editor with the toolbar.

---

# Part 1: Conditional sections and Liquid (new)

## F-01 The "Show only to…" editor button

- **Role**: `owner.a`, `editor.a`.
- **Location**: the email editor on the "Content" step of a newsletter (`/newsletters/<id>/content`), on a sequence step (`/sequences/<id>/steps/<step>`), and in the opt-in email of a list with "Double opt-in" on (`/lists/<id>/edit`).
- **What it must do**: The toolbar has a "Show only to…" button with a funnel icon. It wraps the selected blocks, or the block at the cursor, in a conditional section. With the cursor inside a section and no selection, the button edits that section. The button is pressed (highlighted) when the cursor is in a section. If the selection cannot become a section, the button tells why and does nothing.
- **QA steps**:
  1. Log in as `owner.a`. Open "Newsletters", then "New newsletter". Expected: the "Content" step opens with an empty editor.
  2. Type two paragraphs. Put the cursor in the second paragraph. Click "Show only to…". Expected: the "Who sees this section?" dialog opens (F-02).
  3. Pick a tag and click "Apply". Expected: the paragraph gets a dashed frame with a header "Shown only if: has tag …" (F-03).
  4. Select both paragraphs with the mouse and click "Show only to…". Expected: the dialog opens. After "Apply", both paragraphs are in one section.
  5. Put the cursor inside an existing section, with no selection. Expected: the button looks pressed. Its tooltip says "Edit who sees the section at the cursor."
  6. Click the button there. Expected: the dialog opens with the current condition of that section.
  7. Put the cursor inside one item of a bullet list and click the button. Expected: no dialog. A short text says "This part of the email cannot be limited. Select whole paragraphs, or move the cursor out of the list."
  8. Use only the keyboard: Tab to the button, press Enter. Expected: the dialog opens. When it closes, the focus goes back to the button.
  9. Open a sequence step and the opt-in email of "Beta program". Expected: the button is in both toolbars.
  10. Open "Blocks", then "Create block". Open "Templates", then edit a template. Expected: the button is not in these toolbars (F-10).

## F-02 The "Who sees this section?" dialog

- **Role**: `owner.a`, `editor.a`.
- **Location**: opens from "Show only to…" (F-01) or from "Edit who sees this" (F-03).
- **What it must do**: The dialog sets the condition of one section. "Show this section to" has two choices: "Contacts that match filters" and "Contacts in a segment". A filter has a "Category" (Tags, Lists, Topics, Attributes), a "Match mode" ("Matches any", "Matches all", "Doesn't match any") and values. From the second filter on, a "Connector" (AND, OR) joins it to the filter before it. "Add filter" adds a filter. "Remove filter" removes one. "Apply" is off until the condition is complete, and a text tells what is missing. "Cancel" closes the dialog with no change. The options load again each time the dialog opens.
- **QA steps**:
  1. Open the dialog on a new section. Expected: title "Who sees this section?" and the text "Only the contacts that match see this section. The other contacts get the email without it." One empty filter shows.
  2. Do not pick a value. Expected: "Apply" is off and the text says "Pick at least one tag." (or the list, topic or attribute version).
  3. Category Tags, mode "Matches any", tags `vip` and `gold`. Click "Apply". Expected: the header says the contact has any of the tags vip and gold.
  4. Pick the tag `Sales & Marketing`. Expected: the name shows correctly, with the ampersand, in the dialog and in the header.
  5. Category Lists, mode "Matches all", lists Customers and Newsletter. Expected: "Apply" works. The header names both lists.
  6. Category Topics, pick "Weekly digest". Expected: the topic shows, and you can apply it.
  7. Category Attributes, attribute `country`, operator "Equals", value `MX`. Expected: "Apply" works. The header says "contact attribute country is MX".
  8. Try each attribute operator: Equals, Does not equal, Contains, Does not contain, Greater than, Less than, Is set, Is not set. Expected: "Is set" and "Is not set" need no value. The others need a value before "Apply" works.
  9. Mode "Doesn't match any" with tag `churn-risk`. Expected: the header says that the contact does not have the tag.
  10. Add a second filter with connector OR, and a third with AND. Expected: each filter has its own number ("Filter 1", "Filter 2"). The header sentence shows the connectors.
  11. Remove the middle filter with "Remove filter". Expected: the other filters keep their values. The focus moves to the next filter.
  12. Choose "Contacts in a segment". Expected: a "Segment" list shows "Pro customers in Mexico". "Old leads (archived)" shows but you cannot pick it.
  13. Pick the segment and apply. Expected: the header names the segment.
  14. Open the dialog, change values, click "Cancel". Expected: the section does not change.
  15. Press Escape in the dialog. Expected: the dialog closes with no change. The focus goes back to the control that opened it.
  16. In a second tab, create a new tag. Open the dialog again in the first tab. Expected: the new tag is in the list.
  17. Log in as `owner.b` and open the dialog in a Globex newsletter. Expected: only Globex tags, lists and segments show. No Acme item shows.

## F-03 The section header in the editor

- **Role**: `owner.a`, `editor.a`. `viewer.a` reads it.
- **Location**: above each section in the editor. Open "VIP launch (conditional sections)", step "Content".
- **What it must do**: Each section has a dashed frame. Its header says "Shown only if:" and the condition in plain words. The header has "Edit who sees this" and "Remove (show to everyone)". "Remove" keeps the text and removes only the condition. A section that refers to a deleted tag, list or topic says "(deleted)". A section with an archived segment says "(archived)". If no contact can match, the header says "Nobody sees this section now."
- **QA steps**:
  1. Open "VIP launch (conditional sections)". Expected: three headers. "Shown only if: has tag vip", "Shown only if: contact attribute country is MX" (inside the vip section), and "Shown only if: has tag gold".
  2. Click "Edit who sees this" on the gold section. Expected: the dialog opens with the tag `gold`.
  3. Change it to `vip` and apply. Expected: the header changes at once.
  4. Click "Remove (show to everyone)" on a section. Expected: the frame goes away. The text of the section stays in the email.
  5. Use Undo. Expected: the section comes back with its condition.
  6. Save, then reload the page. Expected: each section and condition is the same as before the reload.
  7. Make a section for the list "Summer" (make the list first, F-16). Save. Delete the list if the app lets you, then open the newsletter again. Expected: the header warns about the missing list, or the app explains the problem. The app does not crash.
  8. Make a section for the segment "Pro customers in Mexico". Archive the segment under "Segments". Open the newsletter again. Expected: the header says "(archived)" and "Nobody sees this section now."
  9. Use a screen reader or the accessibility tree. Expected: each section is a group with a name like "Conditional section: shown only if has tag vip". Each button name includes the condition.

## F-04 Nesting and limits of sections

- **Role**: `owner.a`.
- **Location**: the newsletter editor, then "Save and continue". Also the API (F-08).
- **What it must do**: A section can be inside another section, up to 3 levels deep. A contact sees an inner section only if the contact also matches each outer section. One email can have at most 10 different conditions. One condition can have at most 10 filters. One filter can have at most 100 values. The conditions of one email can refer to at most 200 tags, lists, topics and segments. A save over a limit is refused with a message that names the section number.
- **QA steps**:
  1. Inside a section, select a paragraph and click "Show only to…". Expected: a new section inside the first one.
  2. Make 3 levels and save. Expected: the save works.
  3. Make a 4th level and save. Expected: the save is refused with "Section 4: sections can nest at most 3 levels deep." (the number can differ). Your text stays in the editor.
  4. Make 11 sections, each with a different tag or attribute value. Save. Expected: the save is refused with a message that an email can have at most 10 different conditions.
  5. Make 11 sections with the same condition. Expected: the save works, because they share one condition.
  6. Try 11 filters in one condition. Expected: a clear refusal at save time.

## F-05 Save refusals for conditions

- **Role**: `owner.a`, `owner.b`.
- **Location**: newsletter "Content" step, sequence step "Save changes", list opt-in "Save changes", the API (F-08).
- **What it must do**: A save is refused when a condition refers to a tag, list, topic or segment that does not exist in the organization. The message names the section number and the missing item. For example: `Section 1: the tag "nosuchtag" does not exist.` A section that was saved before keeps working when an unrelated part of the email changes.
- **QA steps**:
  1. Through the API, save a newsletter with a section for the tag `nosuchtag` (F-08 step 6). Expected: HTTP 422 with `Section 1: the tag "nosuchtag" does not exist.`
  2. As `owner.b`, try a section that refers to an Acme list id or segment id through the API. Expected: a refusal. Globex cannot use Acme items.
  3. Open "VIP launch (conditional sections)". Change only the subject. Save. Expected: the save works.

## F-06 Test sends report hidden sections

- **Role**: `owner.a`, `editor.a`.
- **Location**: newsletter "Schedule" step, box "Send yourself a test", button "Send test email" (`/newsletters/<id>/schedule`). Sequence step page, button "Send test email".
- **What it must do**: A test send goes to the address of the logged-in user. The success message tells how many sections the test hid, because the contact record of the user does not match them. An email with no section says "Test email sent to <email>".
- **QA steps**:
  1. Log in as `owner.a`. Open "VIP launch (conditional sections)" on the "Schedule" step. Click "Send test email". Expected: "Test sent to owner.a@example.com. 1 of 3 conditional sections is hidden in this test, because your contact record does not match it."
  2. Log in as `editor.a` and do the same test send. Expected: "Test sent to editor.a@example.com. 2 of 3 conditional sections are hidden in this test, because your contact record does not match them." The vip section and the MX section inside it are hidden.
  3. As `owner.a`, add the tag `gold` to the contact `owner.a@example.com` (F-14). Send the test again. Expected: "All 3 conditional sections are shown."
  4. Make a newsletter with one section for `vip` and send a test as `owner.a`. Expected: "Test sent to owner.a@example.com. The conditional section is shown."
  5. Send a test of "Spring update (plain)". Expected: "Test email sent to owner.a@example.com".
  6. Open the sequence "Onboarding", step 1, and click "Send test email" as `owner.a`. Expected: the message says that the conditional section is shown. As `editor.a`, it says that 1 of 1 is hidden.
  7. Clear the sender in "Send from" and look at the test box. Expected: "Pick a sender above to enable test sends." The button is off.
  8. Click "Send test email" many times fast. Expected: the button shows "Sending…" and you cannot send twice at the same time. Too many tests in a short time get a rate-limit message, not a crash.
  9. Look at the success message. Expected: it stays long enough to read, and a screen reader announces it.

## F-07 Liquid in the email editor

- **Role**: `owner.a`, `editor.a`.
- **Location**: the subject, the preview text and the content of a newsletter, a sequence step and a list opt-in email.
- **What it must do**: The content accepts Liquid outputs and the tags `{% if %}`, `{% unless %}`, `{% case %}` and `{% for %}`. A save is refused when a `{% %}` tag is broken or not available. The message tells what to correct, and gives the line for the content. An output with no tag, for example `{{ first name }}`, saves as before.
- **QA steps**:
  1. In a new newsletter, type `{% if plan == "pro" %}Pro tip{% endif %}` in the content. Fill a subject. Click "Save and continue". Expected: the save works.
  2. Type `{% if plan == "pro" %}Pro tip` with no `{% endif %}`. Save. Expected: refused with "The html content is not valid Liquid on line 1. Check that each {% if %} and {% for %} has its closing tag." Your text stays.
  3. Type `{% include "x" %}`. Save. Expected: refused with "The html content is not valid Liquid. The {% include %} tag is not available in email content."
  4. Put `Hi {{ name | default: "friend" }}` in the subject. Save. Expected: the save works.
  5. Put `{% if x %}` alone in the subject. Save. Expected: refused, with no line number.
  6. Send a test of a newsletter with `{% for i in (1..3) %}{{ i }}{% endfor %}`. Expected: the test send works.
  7. Look at the "Variables" step after you use `{{ plan }}`. Expected: `plan` is in the list of detected variables, and you can set a default value.
  8. Read each error message. Expected: the words are clear to a person who does not know Liquid. Report each message that only a developer can understand.

## F-08 Liquid and sections through the REST API

- **Role**: a developer with the `owner_a` token.
- **Location**: `POST /api/v1/newsletters`, `PATCH /api/v1/newsletters/<id>`, `POST /api/v1/blocks`. Docs at `/docs/api`.
- **What it must do**: The body can be `html_content` or `markdown_content`. Both accept Liquid. `html_content` accepts conditional sections in this form: `<div data-bm-condition='[{"connector":"and","category":"tags","mode":"any","values":["vip"]}]'>…</div>`. A broken tag or a bad condition returns HTTP 422 with the message in `errors.html_content`.
- **QA steps**:
  1. `GET /api/v1/newsletters` with `Authorization: Bearer <owner_a token>` and `Accept: application/json`. Expected: HTTP 200 with a `data` list. Only Acme newsletters.
  2. `POST /api/v1/newsletters` with `{"title":"x","subject":"s","html_content":"<p>{% if plan == \"pro\" %}Pro only</p>"}`. Expected: HTTP 422. `errors.html_content` says "The html content is not valid Liquid on line 1. …".
  3. Do the same with `{% include "x" %}`. Expected: HTTP 422, "The {% include %} tag is not available in email content."
  4. `POST` with `markdown_content` that has `{% if plan == "pro" %}Pro text{% endif %}`. Expected: HTTP 201 or 200 with the new draft.
  5. `POST` with `html_content` that has one section for the tag `vip`. Expected: the draft saves. `GET` it again: the section is still there.
  6. `POST` with a section for the tag `nosuchtag`. Expected: HTTP 422, `Section 1: the tag "nosuchtag" does not exist.`
  7. `POST /api/v1/newsletters/<id>/test-mail` on a newsletter with a sender. Expected: HTTP 200 with `message` and `sent_to`. With no sender: HTTP 422, "Please select a sender before sending a test email."
  8. Read `/docs/api` for the newsletter body fields. Expected: the docs describe Liquid, Markdown and the section format, and match the behavior.

## F-09 Liquid and sections through the MCP server

- **Role**: a developer with the `owner_a` token and an MCP client, or curl.
- **Location**: `<url>/mcp`. Guide at `/documentation/guides/mcp-server`.
- **What it must do**: The MCP server uses streamable HTTP and the same Bearer tokens as the API. The tools `create-newsletter-tool`, `update-newsletter-tool`, `create-sequence-step-tool` and `update-sequence-step-tool` accept Liquid and sections, with the same refusals as the API. `send-newsletter-test-mail-tool` sends a test. The server never sends to an audience without a confirmed second call.
- **QA steps**:
  1. Send `initialize` to `/mcp` with the Bearer token and `Accept: application/json, text/event-stream`. Expected: a result with `serverInfo.name` "BYOMailer" and instructions.
  2. Send `tools/list`. Expected: tools such as `list-newsletters-tool`, `create-newsletter-tool`, `send-newsletter-test-mail-tool` and `schedule-newsletter`.
  3. Call `create-newsletter-tool` with `markdown_content` that has a valid `{% if %}` block. Expected: a new draft id.
  4. Call it with a broken `{% if %}`. Expected: an error result with the Liquid message. No draft is made.
  5. Call it with `html_content` that has a section for `vip`. Expected: the draft saves. `newsletter-content-tool` returns the section.
  6. Call `send-newsletter-test-mail-tool` for that draft. Expected: a success text with `sent_to`.
  7. Call `schedule-newsletter` without `confirm_live`. Expected: a preview of the change and the contacts. Nothing is scheduled.
  8. Use the `viewer_a` token. Expected: only tools that read data are listed. A write tool is refused.
  9. Use no token. Expected: HTTP 401.

## F-10 Sections are refused in blocks and email templates

- **Role**: `owner.a`, a developer.
- **Location**: `/blocks`, `/email-templates`, `POST /api/v1/blocks`.
- **What it must do**: A block and an email template cannot have a conditional section. Their editors have no "Show only to…" button. A save that has a section is refused with "A block cannot have a conditional section." or "An email template cannot have a conditional section."
- **QA steps**:
  1. Open "Blocks", then "Create block". Expected: no "Show only to…" button.
  2. Edit "Acme branded wrapper" under "Templates". Expected: no "Show only to…" button.
  3. `POST /api/v1/blocks` with a name like `vip_note` and `html_content` that has a section. Expected: HTTP 422, "A block cannot have a conditional section."
  4. Copy a section from a newsletter editor and paste it into a block or a template editor. Save. Expected: the save is refused with the message above, or the paste drops the condition. The app never saves a hidden section without a message.
  5. Insert the block `footer_signature` into a newsletter section with "Insert block". Expected: the block shows inside the section.

## F-11 Old content stays editable

- **Role**: `owner.a`.
- **Location**: "Old promo (legacy text)" and "Spring update (plain)".
- **What it must do**: Content from before Liquid still opens, saves and sends. "Old promo (legacy text)" has the text `{% off %}`, which is not valid Liquid. You can edit and save other parts. If you add, remove or change a `{% %}` tag, the normal Liquid check applies. `{{ first name }}` (with a space) still saves.
- **QA steps**:
  1. Open "Old promo (legacy text)". Expected: the content shows "Use the code {% off %} at checkout for 20% off."
  2. Change other words and save. Expected: the save works. The next step opens.
  3. Add `{% if x %}` and save. Expected: refused with a Liquid message about `{% off %}` or the new tag.
  4. Open "Spring update (plain)". Change the title and save. Expected: the save works.
  5. Send a test of both newsletters. Expected: each test send succeeds.

## F-12 Send a newsletter with sections

- **Role**: `owner.a`.
- **Location**: newsletter "Schedule" step: "Schedule send", "Send now", "Save draft".
- **What it must do**: Each contact gets only the sections that match it. Content with sections or Liquid goes out as one email for each contact. After the send, the newsletter page shows the recipients and their status.
- **QA steps**:
  1. Do all test sends of F-06 first. A sent newsletter is locked.
  2. Open "VIP launch (conditional sections)", "Schedule" step. Click "Send now". Expected: the dialog "Send newsletter now?". Click "Keep editing". Expected: nothing is sent.
  3. Click "Send now" again and confirm. Expected: the newsletter page opens. The status becomes "Sent". The recipients are the 9 subscribed contacts. `hana.unsub@example.com` is not a recipient.
  4. Try to edit the content of the sent newsletter. Expected: the app does not let you change it, or explains that it is locked.
  5. Make a new newsletter with a section. Set "Schedule for later" to 2 minutes from now, click "Schedule send" and confirm. Expected: the message "Newsletter scheduled for …" with the time zone. The status is "Scheduled". After about 2 minutes, the status becomes "Sent".
  6. Schedule another one. Before its time, click "Unschedule" on its page. Expected: it goes back to draft.

---

# Part 2: Core flows

## F-13 Log in, log out and the dashboard

- **Role**: all accounts.
- **Location**: `/login`, `/dashboard`, the user menu at the bottom of the sidebar.
- **What it must do**: A user logs in with "Email address" and "Password", then lands on the dashboard. Wrong credentials give a clear error. Many wrong tries are rate limited. The dashboard shows the sending quota, send counts, contact growth, and the latest newsletters, contacts and sequences.
- **QA steps**:
  1. Open `/`. Expected: the login page.
  2. Log in as `owner.a`. Expected: `/dashboard` opens.
  3. Log in with a wrong password. Expected: an error. The email stays in the field.
  4. Try a wrong password 6 or more times. Expected: a message that tells you to wait. No crash.
  5. Log out from the user menu. Open `/dashboard`. Expected: you go to the login page.
  6. Click "Forgot password". Expected: the reset form works and shows a neutral message. You cannot read the reset email in this instance.

## F-14 Contacts

- **Role**: `owner.a`, `editor.a`. `viewer.a` reads.
- **Location**: `/contacts`, `/contacts/create`, `/contacts/<id>`, `/contacts/import`, `/contacts/export`.
- **What it must do**: The list shows contacts with the filters "Lists", "Tags", "Status" and a search. Unsubscribed contacts are hidden by default. "Create contact" needs an email. The name is optional. The contact page shows attributes, tags, lists, sequences, topics and "Messages sent". You can add, edit and remove attributes, tags and lists there, and unsubscribe or subscribe the contact. "Import contacts" takes a CSV file. "Export" downloads a CSV file.
- **QA steps**:
  1. Open "Contacts". Expected: 9 contacts. `hana.unsub@example.com` is not in the list until you change "Status".
  2. Filter by the tag `Sales & Marketing`. Expected: only Carla Sales.
  3. Create a contact `new.person@example.com`. Expected: the contact page opens.
  4. Create the same email again. Expected: a clear duplicate error.
  5. Create a contact with the email `not-an-email`. Expected: a validation error.
  6. On a contact, use "Add attribute" with key `plan` and value `pro`. Edit it. Remove it. Expected: each change shows at once.
  7. Use "Add tag" with a new tag name. Expected: the tag is made and added.
  8. Use "Add list" with "Beta program". Expected: the contact joins the list. The list asks for opt-in, so the app sends an opt-in email.
  9. Click "Unsubscribe", then subscribe the contact again. Expected: the status changes each time.
  10. Import a small CSV file with the columns `email,name,plan`. Expected: an import status shows. The contacts appear with the attribute.
  11. Click "Export". Expected: a CSV file downloads with the contacts.

## F-15 Tags

- **Role**: `owner.a`.
- **Location**: `/tags`.
- **What it must do**: The page lists the tags with contact counts. "Create tag" adds a tag. Tag names are unique in one organization.
- **QA steps**:
  1. Open "Tags". Expected: 5 tags with counts.
  2. Create the tag `vip` again. Expected: a duplicate error.
  3. Create a tag with emoji, or with 255 characters. Expected: it saves, or a clear limit message shows.

## F-16 Lists and topics

- **Role**: `owner.a`.
- **Location**: `/lists`, `/lists/create`, `/lists/<id>`, `/lists/<id>/edit`.
- **What it must do**: A list groups contacts. A list can have topics, so a subscriber can leave one topic and stay on the list. "New topic" adds a topic. "Delete" removes it.
- **QA steps**:
  1. Create the list "Summer". Expected: the list page opens.
  2. On "Customers", click "New topic" and add "Events". Expected: the topic shows with its subscriber count.
  3. Delete the topic "Events". Expected: a confirmation, then the topic goes away.
  4. Click "View contacts". Expected: the contacts page, filtered by this list.

## F-17 Opt-in email of a list

- **Role**: `owner.a`.
- **Location**: `/lists/<id>/edit`, switch "Double opt-in".
- **What it must do**: With "Double opt-in" on, the list has a "Send from", a "Subject" and a "Content" for the confirmation email. The content needs `{{opt_in_url}}`. The editor has "Show only to…". A contact that joins gets the email. Newsletters reach the contact only after it confirms.
- **QA steps**:
  1. Open "Beta program", then "Edit". Expected: "Double opt-in" is on, with the subject "Confirm your place in the Acme beta".
  2. Add a section for `vip` in the content and click "Save changes". Expected: the save works.
  3. Turn on "Double opt-in" for "Summer" with no sender. Save. Expected: a clear error asks for a sender.

## F-18 Attributes

- **Role**: `owner.a`.
- **Location**: `/attributes`.
- **What it must do**: The page lists the contact attributes (`{{ country }}`, `{{ plan }}`, `{{ signup_date }}`) with a global default. "Edit" sets the default. Emails use the default when a contact has no value.
- **QA steps**:
  1. Set the default of `plan` to `free`. Expected: the table shows the new default.
  2. As `owner.a`, remove `plan` from your own contact. Send a test of a newsletter with `{{ plan }}`. Expected: the test send works.

## F-19 Segments

- **Role**: `owner.a`.
- **Location**: `/segments`, `/segments/create`, `/segments/<id>`, `/segments/<id>/edit`.
- **What it must do**: A segment saves a set of filters. The index has "Active" and "Archived" tabs. A segment page shows the contact count and the matching contacts. A segment needs at least one filter. You can archive a segment.
- **QA steps**:
  1. Open "Pro customers in Mexico". Expected: 2 contacts match, and 1 is an eligible recipient (subscribed).
  2. Click "New segment" and save with no filter. Expected: refused. The page says that a segment needs at least one filter.
  3. Create "Gold people" with the tag `gold`. Expected: the count is 3.
  4. Archive it. Expected: it moves to "Archived". The section dialog shows it as "(archived)", and you cannot pick it.

## F-20 Newsletters: create and edit

- **Role**: `owner.a`, `editor.a`.
- **Location**: `/newsletters`, "New newsletter", steps "Content", "Variables", "Audience", "Preview", "Schedule".
- **What it must do**: The index has the tabs All, Draft, Scheduled, Queued, A/B testing, Sent and Failed. "New newsletter" opens the wizard. "Content" has "Title", "Subject", "Preview text", the editor and "Use template". "Variables" shows when the content uses variables. "Audience" sets filters or a saved segment and shows the recipient count. "Preview" shows the email. "Schedule" sets the sender, the time and the test send. If you leave a step with changes that are not saved, the app asks "Leave without saving?".
- **QA steps**:
  1. Create a newsletter. Fill "Subject" and the content. Click "Save and continue". Expected: the next step opens.
  2. Leave the subject empty and save. Expected: a clear error under "Subject".
  3. Click "Use template" and pick "Acme branded wrapper". Expected: the template frames the content. "Remove template" removes it.
  4. Change a field, then click another step in the step bar. Expected: "Leave without saving?" with "Leave" and "Stay".
  5. On "Variables", set a default for `name`. Click "Save & continue". Expected: the next step opens.
  6. On "Preview", look at the email. Expected: the content shows. A variant switch shows for an A/B test.
  7. On "Schedule", click "Save draft". Expected: the newsletter stays a draft.
  8. Use "Edit title" on the newsletter page. Expected: the title changes.
  9. Delete a draft newsletter. Expected: a confirmation, then it goes away.

## F-21 A/B testing

- **Role**: `owner.a`.
- **Location**: the "Content" step, switch "Enable A/B testing".
- **What it must do**: With A/B on, the step shows "Variant A" and "Variant B" fields for the subject, the preview text and the content. Variant B needs a subject and content. The send splits the audience 50/50. Each variant editor has "Show only to…".
- **QA steps**:
  1. Turn on "Enable A/B testing". Expected: the "Variant B" fields show.
  2. Save with no "Variant B — Subject". Expected: an error for variant B.
  3. Put a section in variant B only. Save. Expected: the save works.
  4. On "Preview", switch between "Variant A" and "Variant B". Expected: each one shows its own content.

## F-22 Audience of a newsletter

- **Role**: `owner.a`.
- **Location**: the "Audience" step.
- **What it must do**: "Custom filters" builds filters (Lists, Topics, Attributes, Tags, Contact created date, Engagement, Location). "Saved segment" picks a segment. The text "This newsletter will be sent to N contacts." updates. With no filter, the dialog "Send to all contacts?" asks for a confirmation.
- **QA steps**:
  1. Add a filter: Tags, "Matches any", `vip`. Expected: the count changes to the subscribed vip contacts.
  2. Choose "Saved segment", then "Pro customers in Mexico". Expected: the count is 1.
  3. Remove all filters and continue. Expected: "Send to all contacts?" with "Continue without filters" and "Add filters".

## F-23 Newsletter report

- **Role**: `owner.a`, `viewer.a`.
- **Location**: `/newsletters/<id>` for "Winter recap (sent)".
- **What it must do**: The page shows the sent time, the sender, the delivery progress, the open, click and unsubscribe rates, and the recipients with a status filter. "Export CSV" downloads the recipients.
- **QA steps**:
  1. Open "Winter recap (sent)". Expected: 4 recipients, open rate 75%, click rate 25%.
  2. Filter the recipients by "Opened". Expected: only opened rows.
  3. Click "Export CSV". Expected: a CSV file downloads.

## F-24 Sequences and steps

- **Role**: `owner.a`, `editor.a`.
- **Location**: `/sequences`, `/sequences/create`, `/sequences/<id>`, `/sequences/<id>/steps/<step>`.
- **What it must do**: A sequence is a drip campaign. "Create sequence" needs a name. "Add step" adds an email with a delay in days or hours. Each step has its own subject, sender, content, "Step filters", "Send test email", "Save changes" and "Delete step". A sequence and each step go live with their own status switch. The sequence page has "Audience filters" and "Variable defaults".
- **QA steps**:
  1. Open "Onboarding". Expected: 2 draft steps. Step 1 "Sends 0 days after enrollment". Step 2 "Sends 2 days after previous email".
  2. Open step 1. Expected: the editor shows the section "Shown only if: has tag vip".
  3. Change the delay to 3 hours and click "Save changes". Expected: the save works.
  4. Add a step with an empty subject. Expected: a clear error.
  5. Set the sequence to live, then step 1 to live. Expected: a confirmation each time. The status changes.
  6. On the contact page of `ana.vip@example.com`, use "Add to sequence" with "Onboarding". Expected: the sequence shows 1 contact in the sequence.
  7. Delete step 2. Expected: a confirmation, then it goes away.

## F-25 Blocks

- **Role**: `owner.a`.
- **Location**: `/blocks`, `/blocks/create`, `/blocks/<id>/edit`, "Insert block" in the editor.
- **What it must do**: A block is a reusable piece of content. The name has only lowercase letters, numbers and underscores. An email uses it as `{{ block.<name> }}`. "Insert block" in the editor adds a block.
- **QA steps**:
  1. Open "Blocks". Expected: `footer_signature` with its usage `{{ block.footer_signature }}`.
  2. Create a block named `Footer 2`. Expected: refused with "The name may only contain lowercase letters, numbers, and underscores."
  3. Create `promo_note` with the variable `{{ name }}`. Expected: the save works.
  4. In a newsletter, click "Insert block" and pick `footer_signature`. Expected: the block goes into the content.
  5. Delete a block that a newsletter uses. Expected: a warning or a clear result. The app never leaves a broken email without a warning.

## F-26 Email templates

- **Role**: `owner.a`.
- **Location**: `/email-templates`, `/email-templates/create`, `/email-templates/<id>/edit`.
- **What it must do**: A template is a frame with a `{{ content }}` placeholder. "New template" offers "Start from scratch" and starters. Each template has "Edit", "Duplicate" and "Archive". A star marks the default template. The editor has "Insert content placeholder".
- **QA steps**:
  1. Click "New template", then "Start from scratch". Expected: the editor opens with a content slot.
  2. Remove the content placeholder and save. Expected: refused, because the template needs `{{ content }}`.
  3. Duplicate "Acme branded wrapper". Expected: a copy shows.
  4. Mark the copy as default. Expected: a new newsletter starts with it.
  5. Archive the copy. Expected: it leaves "My Templates".

## F-27 Team and roles

- **Role**: `owner.a` (team admin), `editor.a`, `viewer.a`.
- **Location**: `/settings/team`.
- **What it must do**: An admin invites teammates with "Full name", "Email address" and "Role after joining" (Admin, Editor, Viewer). An invitation expires after 24 hours. An admin changes a role with "Update" and removes a member with "Archive member". A Viewer reads all data of the organization but cannot change it or send email. The app refuses each change by a Viewer with a message about read-only access.
- **QA steps**:
  1. As `owner.a`, invite `new.teammate@example.com` as Editor. Expected: the member shows as invited.
  2. As `viewer.a`, open a newsletter and try to save the content. Expected: refused with a clear read-only message. Nothing changes.
  3. As `viewer.a`, try "Send test email", "Create contact" and "Create tag". Expected: the app refuses each one, or does not offer it.
  4. As `viewer.a`, open `/settings/team`. Expected: the viewer cannot change roles.
  5. As `editor.a`, create a tag. Expected: it works.
  6. As `owner.a`, change `viewer.a` to Editor, then back to Viewer. Expected: each change works.

## F-28 API tokens

- **Role**: `owner.a`, `viewer.a`.
- **Location**: `/settings/api-tokens`.
- **What it must do**: A user makes a token with "Token name", "Access" (Read only, Read and write) and "Expiration" (Never, after 30, 90 or 365 days). The token value shows one time only. "Delete" revokes a token. A read-only token cannot change data or send email.
- **QA steps**:
  1. Make a read-only token. Expected: the value shows one time, with a text that tells you to copy it.
  2. Reload the page. Expected: the value does not show again.
  3. Use the token for `POST /api/v1/tags`. Expected: HTTP 403, "You have read-only access."
  4. Delete the token and use it again. Expected: HTTP 401.
  5. Click "Download Postman Collection". Expected: a JSON file downloads.

## F-29 Public REST API

- **Role**: a developer with a token.
- **Location**: `/api/v1/...`. Docs: `/docs/api` (interactive), `/docs/api.json` (OpenAPI), `/documentation/api` (guide pages), `/byomailer-docs.md`.
- **What it must do**: All endpoints need `Authorization: Bearer <token>`. They return JSON. List endpoints use cursor pagination (`meta.next_cursor`). A path with no `v1`, for example `/api/contacts`, redirects with HTTP 308 to `/api/v1/contacts`. The resources are contacts, tags, lists and topics, blocks, email identities, email templates, newsletters, email logs, projects, sequences and steps, and webhook endpoints.
- **QA steps**:
  1. `GET /api/v1/contacts`. Expected: HTTP 200, a `data` list and cursor fields in `meta`.
  2. `GET /api/v1/contacts` with no token. Expected: HTTP 401 `{"message":"Unauthenticated."}`.
  3. `GET /api/contacts`. Expected: HTTP 308 to `/api/v1/contacts`.
  4. `POST /api/v1/lists/<Customers id>/contacts` with a new email. Expected: the contact is made and joins the list.
  5. `PATCH /api/v1/contacts/<id>` with a new name. Expected: HTTP 200 with the new name.
  6. Send a bad body (wrong types, missing fields). Expected: HTTP 422 with field errors.
  7. Compare 5 endpoints in `/docs/api` with the real responses. Expected: the fields and the status codes match.

## F-30 MCP server for AI clients

- **Role**: a developer with a token.
- **Location**: `<url>/mcp`. Guide: `/documentation/guides/mcp-server`.
- **What it must do**: The guide shows the endpoint of this instance and commands for Claude Code and the Codex CLI. The server reads stats and content, makes drafts, sends tests, and asks for a confirmation before each live change. F-09 has the steps for Liquid and sections.
- **QA steps**:
  1. Open the guide. Expected: the endpoint is `<url>/mcp`. The commands use this URL.
  2. Do the guide steps with curl or an MCP client. Expected: the steps work as written.

## F-31 Documentation pages

- **Role**: anyone, logged in or not.
- **Location**: `/documentation` (goes to "Getting started"), `/documentation/api` and its sub-pages, `/documentation/guides/<guide>`.
- **What it must do**: The guides explain the setup of Amazon SES, email templates, Liquid and conditional sections, and the MCP server. The API pages list each endpoint with examples. Each page works on a phone and in dark mode.
- **QA steps**:
  1. Open `/documentation`. Expected: "Getting started" opens.
  2. Open `/documentation/guides/email-templates`. Expected: it explains Liquid and conditional sections in plain words, with "Show only to…" and "Who sees this section?".
  3. Open each link in the sidebar. Expected: no broken page.

## F-32 Settings

- **Role**: all accounts.
- **Location**: `/settings/profile`, `/settings/password`, `/settings/two-factor`, `/settings/appearance`, `/settings/identities`, `/settings/email-credentials`, `/settings/webhooks`, `/settings/storage`.
- **What it must do**: A user changes the name and the email, the password, two-factor authentication and the appearance (light, dark, system). Admins see email identities, AWS credentials, webhooks and storage.
- **QA steps**:
  1. Change the password with a wrong current password. Expected: a clear error.
  2. Switch the appearance to dark. Expected: all pages are readable in dark mode.
  3. Open "Email identities". Expected: "news@example.com" shows as "Verified".
  4. Open "Two-Factor Auth". Expected: it asks for the password first.

## F-33 Organization isolation

- **Role**: `owner.b` against org A, and `owner.a` against org B.
- **Location**: all pages and endpoints. The ids are in the instance facts under `records`.
- **What it must do**: A user sees and changes only the data of the own organization. A request for a record of another organization returns "not found" (HTTP 404). It never shows the data.
- **QA steps**:
  1. As `owner.b`, open `/newsletters/<org_a_newsletter_conditional_id>`. Expected: 404.
  2. As `owner.a`, open `/newsletters/<org_b_newsletter_id>`. Expected: 404. The text "Globex internal plans" never shows.
  3. With the `owner_b` token, `GET /api/v1/newsletters/<org A id>`. Expected: HTTP 404, "No newsletter with ID … exists in this account."
  4. As `owner.b`, open the section dialog. Expected: only Globex tags and lists.
  5. Do the same tests with contacts, lists, segments, sequences, blocks and templates. Expected: 404 each time.

## F-34 Instance admin

- **Role**: `owner.a` (instance owner). No other account can reach it.
- **Location**: `/admin/users`, `/admin/settings`.
- **What it must do**: The instance owner sees all users of all organizations, can deactivate a user, and can change the instance settings. A deactivated user cannot log in, use a token or the MCP server, or send email. Each other user gets a 404.
- **QA steps**:
  1. As `owner.a`, open "Admin". Expected: 4 users in 2 organizations.
  2. Deactivate `editor.a`. Log in as `editor.a`. Expected: the login is refused, or the session ends with a clear message.
  3. Use the `editor_a` token after the deactivation. Expected: refused.
  4. Activate `editor.a` again. Expected: the login works.
  5. As `owner.b` and as `viewer.a`, open `/admin/users`. Expected: 404.
