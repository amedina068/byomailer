<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useDocumentationSidebar } from '@/composables/useDocumentationSidebar';
import DocumentationLayout from '@/layouts/documentation/DocumentationLayout.vue';

const { activeSection, sidebarItems } =
    useDocumentationSidebar('email-templates');
</script>

<template>
    <Head title="Email Templates: Reusable Layouts with a Content Slot">
        <meta
            head-key="description"
            name="description"
            content="Design a reusable email template once, then drop the body of each newsletter or sequence step into its editable content slot in BYOMailer."
        />
    </Head>

    <DocumentationLayout
        :active-section="activeSection"
        :sidebar-items="sidebarItems"
    >
        <div class="mb-8">
            <h1 class="text-4xl font-bold tracking-tight">Email Templates</h1>
            <p class="mt-4 text-lg text-muted-foreground">
                Design a reusable shell once, then drop a per-newsletter or
                per-step body into its editable content slot.
            </p>
        </div>

        <section class="mb-12">
            <h2 class="mb-4 text-2xl font-bold">How it works</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Content slot</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <p class="text-sm text-muted-foreground">
                            Every template must contain exactly one
                            <code>&#123;&#123; content &#125;&#125;</code>
                            placeholder. That slot is the only region a
                            newsletter or sequence step can edit once the
                            template is applied — header, footer, layout,
                            branding stay locked.
                        </p>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base"
                            >Default template</CardTitle
                        >
                    </CardHeader>
                    <CardContent>
                        <p class="text-sm text-muted-foreground">
                            Each client has exactly one default template. New
                            newsletters and sequence steps pre-apply it
                            automatically. Set the default from the templates
                            list by clicking the star on any template.
                        </p>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">Starters</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <p class="text-sm text-muted-foreground">
                            Starter templates are not usable directly. When you
                            click <strong>New template</strong> you pick a
                            starter or start blank — either way, a fresh
                            client-owned copy opens in the editor.
                        </p>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle class="text-base"
                            >Unsubscribe link</CardTitle
                        >
                    </CardHeader>
                    <CardContent>
                        <p class="text-sm text-muted-foreground">
                            BYOMailer no longer appends an unsubscribe footer
                            automatically. Templates must include a
                            <code
                                >&#123;&#123; unsubscribe_url &#125;&#125;</code
                            >
                            anchor. Saving without one triggers a deliverability
                            warning.
                        </p>
                    </CardContent>
                </Card>
            </div>
        </section>

        <section class="mb-12">
            <h2 class="mb-4 text-2xl font-bold">Creating a template</h2>
            <ol
                class="ml-6 list-decimal space-y-2 text-sm text-muted-foreground"
            >
                <li>
                    Go to <code>/email-templates</code> and click
                    <strong>New template</strong>.
                </li>
                <li>
                    Pick a starter or choose
                    <strong>Start from scratch</strong>.
                </li>
                <li>
                    Edit shell content freely. Use the placeholder button in the
                    toolbar to insert
                    <code>&#123;&#123; content &#125;&#125;</code> exactly once.
                </li>
                <li>
                    Keep the unsubscribe + manage-preferences links at the
                    bottom.
                </li>
                <li>
                    Save. The first template you create becomes your default
                    automatically.
                </li>
            </ol>
        </section>

        <section class="mb-12">
            <h2 class="mb-4 text-2xl font-bold">Applying a template</h2>
            <p class="mb-4 text-muted-foreground">
                Newsletter and sequence step editors always open with the
                client's default template applied. To switch templates, click
                <strong>Change template</strong>. The editor shows the full
                template HTML but only the content slot is editable — the rest
                is visually muted and locked.
            </p>
            <p class="mb-4 text-muted-foreground">
                Switching templates migrates your current slot content into the
                new shell. Removing the template unwraps your slot back into a
                plain editor.
            </p>
            <p class="text-muted-foreground">
                A/B tests share a single template between variants A and B —
                each variant has its own slot content, not its own template.
            </p>
        </section>

        <section class="mb-12">
            <h2 class="mb-4 text-2xl font-bold">Template variables</h2>
            <p class="mb-4 text-muted-foreground">
                Templates support the same
                <code class="text-sm">&#123;&#123; variable &#125;&#125;</code>
                syntax used everywhere else. Variables resolve per recipient at
                send time:
            </p>
            <pre
                class="rounded-md border border-border bg-muted p-4 text-sm"
            ><code>&lt;h1&gt;Welcome, &#123;&#123; name &#125;&#125;!&lt;/h1&gt;
&lt;p&gt;Thanks for signing up with &#123;&#123; email &#125;&#125;.&lt;/p&gt;
&lt;p style="font-size:12px"&gt;
  &lt;a href="&#123;&#123; unsubscribe_url &#125;&#125;"&gt;Unsubscribe&lt;/a&gt; ·
  &lt;a href="&#123;&#123; preferences_url &#125;&#125;"&gt;Manage preferences&lt;/a&gt;
&lt;/p&gt;</code></pre>
            <p class="mt-4 text-muted-foreground">
                Any contact attribute is available, plus
                <code class="text-sm"
                    >&#123;&#123; unsubscribe_url &#125;&#125;</code
                >
                and
                <code class="text-sm"
                    >&#123;&#123; preferences_url &#125;&#125;</code
                >
                which are per-email signed URLs.
            </p>
        </section>

        <section class="mb-12">
            <h2 class="mb-4 text-2xl font-bold">
                Show a section to some contacts only
            </h2>
            <p class="mb-4 text-muted-foreground">
                Use a conditional section for text that only some contacts must
                get. For example: Show a VIP thank-you only to contacts with the
                tag vip. Contacts who match see the text. Other contacts see
                nothing in its place.
            </p>
            <p class="mb-4 text-muted-foreground">
                Newsletters (both A/B variants, also with an email template),
                sequence steps and opt-in emails can have conditional sections.
                Blocks and email templates cannot.
            </p>

            <h3 class="mb-2 text-lg font-semibold">In the editor</h3>
            <ol
                class="mb-4 ml-6 list-decimal space-y-2 text-sm text-muted-foreground"
            >
                <li>
                    Select the blocks to show only to some contacts, or put the
                    cursor in one block.
                </li>
                <li>Click <strong>Show only to…</strong> in the toolbar.</li>
                <li>
                    In <strong>Who sees this section?</strong>, choose contacts
                    that match filters, or contacts in a segment.
                </li>
                <li>
                    Add filters for contact attributes, tags, lists or topics.
                    For a segment, choose the segment.
                </li>
                <li>Click <strong>Apply</strong>.</li>
            </ol>
            <p class="mb-4 text-muted-foreground">
                To change who sees a section, click
                <strong>Edit who sees this</strong> on the section. You can also
                put the cursor in the section and click
                <strong>Show only to…</strong>. To show the section to all
                contacts, click <strong>Remove (show to everyone)</strong>. Your
                text stays.
            </p>
            <ul class="mb-6 list-disc space-y-2 pl-6 text-muted-foreground">
                <li>
                    An email can have sections for 10 different groups of
                    contacts at most.
                </li>
                <li>
                    A section can be inside another section, 3 levels deep at
                    most.
                </li>
                <li>
                    If a tag, list or topic is deleted after the save, a
                    condition in mode any skips it, and the other values still
                    count. If no value is left, the section is hidden. In mode
                    all or none, the deleted value hides the section. If the
                    segment is deleted or archived, the section is hidden.
                </li>
            </ul>

            <h3 class="mb-2 text-lg font-semibold">
                By hand (API, MCP, Markdown and HTML)
            </h3>
            <p class="mb-4 text-muted-foreground">
                Put the content in a <code>&lt;div&gt;</code> with a
                <code>data-bm-condition</code> attribute. The value is a JSON
                list of
                <a
                    href="/documentation/api/filters"
                    class="font-medium text-primary hover:underline"
                    >audience filters</a
                >
                with the categories <code>attributes</code>, <code>tags</code>,
                <code>lists</code> and <code>topics</code>. For a segment, the
                value is <code>{"segment_id": n}</code>. Put the value in single
                quotes. In double quotes, write each <code>"</code> as
                <code>&amp;quot;</code>.
            </p>
            <pre
                class="mb-4 overflow-x-auto rounded-md border border-border bg-muted p-4 text-sm"
            ><code>&lt;div data-bm-condition='[{"category":"tags","mode":"any","values":["vip"]}]'&gt;
  &lt;p&gt;Thanks for being a VIP.&lt;/p&gt;
&lt;/div&gt;</code></pre>
            <pre
                class="overflow-x-auto rounded-md border border-border bg-muted p-4 text-sm"
            ><code>&lt;div data-bm-condition='{"segment_id": 4}'&gt;
  &lt;p&gt;Your early access code is below.&lt;/p&gt;
&lt;/div&gt;</code></pre>
            <ul
                class="mt-4 mb-6 list-disc space-y-2 pl-6 text-muted-foreground"
            >
                <li>
                    A condition cannot contain
                    <code>&#123;&#123;</code> or <code>&#123;%</code>.
                </li>
                <li>
                    A section has no else part. The mode <code>none</code>
                    shows the section to the contacts that do not match.
                </li>
                <li>
                    An email can have 10 different conditions. Sections nest 3
                    levels deep at most.
                </li>
                <li>
                    A condition can have 10 filters. A filter can have 100
                    values, and each value can have 4096 bytes.
                </li>
                <li>
                    The conditions of an email can refer to 200 tags, lists,
                    topics and segments.
                </li>
            </ul>

            <h3 class="mb-2 text-lg font-semibold">Send and test</h3>
            <ul class="list-disc space-y-2 pl-6 text-muted-foreground">
                <li>
                    Tag names match without regard to case. The condition
                    <code>VIP</code> matches the tag <code>vip</code>.
                </li>
                <li>
                    If a tag, list or topic is deleted after the save, a
                    condition in mode any skips it, and the other values still
                    count. If no value is left, the section is hidden. In mode
                    all or none, the deleted value hides the section. If the
                    segment is deleted or archived, the section is hidden.
                </li>
                <li>
                    If BYOMailer cannot read the structure of a section, that
                    email fails and the other emails still go out.
                </li>
                <li>
                    An email with a conditional section sends one email for each
                    contact. It sends more slowly than a plain email.
                </li>
                <li>
                    A test send uses the contact with your test email address.
                    The message tells how many sections the test shows, for
                    example: "Test sent to you@example.com. 2 of 3 conditional
                    sections are hidden in this test, because your contact
                    record does not match them." or "Test sent to
                    you@example.com. All 3 conditional sections are shown."
                </li>
                <li>
                    If the Liquid of a test has an error, the message names the
                    part: subject, preview text or content. A syntax error also
                    names the line, for example: "Failed to send test email. The
                    error is in the content. Liquid error on line 3. Correct the
                    content and send again."
                </li>
                <li>
                    Old content shows, saves and sends the same as before. Only
                    a hand-written <code>&lt;div&gt;</code> with
                    <code>data-bm-condition</code> in old content becomes a
                    conditional section.
                </li>
            </ul>
        </section>

        <section id="liquid" class="mb-12 scroll-mt-6">
            <h2 class="mb-4 text-2xl font-bold">Liquid tags and filters</h2>
            <p class="mb-4 text-muted-foreground">
                Subjects, preview texts and bodies use Liquid. You can show text
                to some contacts only and change a value with a filter:
            </p>
            <pre
                class="overflow-x-auto rounded-md border border-border bg-muted p-4 text-sm"
            ><code>&#123;% if plan == "pro" %&#125;
  &lt;p&gt;Thanks for your Pro plan.&lt;/p&gt;
&#123;% else %&#125;
  &lt;p&gt;Try Pro free for 14 days.&lt;/p&gt;
&#123;% endif %&#125;
&lt;p&gt;Hi &#123;&#123; name | default: "friend" | capitalize &#125;&#125;&lt;/p&gt;</code></pre>
            <p class="my-4 text-muted-foreground">
                A loop repeats text for each item of a list attribute. Write
                loops in the API, MCP, Markdown and HTML templates only. The
                visual editor does not keep a loop.
            </p>
            <pre
                class="overflow-x-auto rounded-md border border-border bg-muted p-4 text-sm"
            ><code>&lt;ul&gt;&#123;% for item in interests %&#125;&lt;li&gt;&#123;&#123; item &#125;&#125;&lt;/li&gt;&#123;% endfor %&#125;&lt;/ul&gt;</code></pre>
            <ul class="mt-4 list-disc space-y-2 pl-6 text-muted-foreground">
                <li>
                    Each <code>&#123;&#123; &#125;&#125;</code> output is
                    HTML-escaped. Write HTML tags in the content, not in a
                    variable.
                </li>
                <li>
                    A missing or empty attribute is false in
                    <code>&#123;% if %&#125;</code>.
                </li>
                <li>
                    Attribute values are text. Compare them with text, for
                    example <code>&#123;% if count == "5" %&#125;</code>.
                </li>
                <li>
                    A range must use two whole numbers and hold 1000 numbers or
                    less, for example <code>(1..5)</code>.
                </li>
                <li>
                    The <code>render</code>, <code>include</code>,
                    <code>echo</code>, <code>liquid</code>,
                    <code>cycle</code> and <code>ifchanged</code> tags are not
                    available.
                </li>
                <li>
                    Print a variable directly, not through
                    <code>&#123;% capture %&#125;</code>. A captured value is
                    escaped two times.
                </li>
                <li>
                    A save refuses only a <code>&#123;% %&#125;</code> tag that
                    is not valid. Other text saves and sends the old way. The
                    message of a body error names the line.
                </li>
                <li>
                    Content that uses only
                    <code>&#123;&#123; variable &#125;&#125;</code> placeholders
                    sends the same as before.
                </li>
                <li>
                    An email that uses Liquid tags or filters sends one email
                    for each contact. It sends more slowly than a plain email.
                </li>
            </ul>
        </section>
    </DocumentationLayout>
</template>
