<script lang="ts">
import type { Field } from '@/components/documentation/FieldList.vue';

/**
 * The subject, preview_text and html_content fields of a newsletter write
 * request. The create and the update endpoints use the same Liquid text.
 */
export const liquidContentFields = (whenLive: string): Field[] => [
    {
        name: 'subject',
        type: 'string',
        description: `The email subject line. Max 255 characters. Supports Liquid. ${whenLive}`,
    },
    {
        name: 'preview_text',
        type: 'string',
        description:
            'Optional inbox preheader shown next to the subject in Gmail and Apple Mail. Max 255 characters. Supports Liquid, for example {{ name }}.',
    },
    {
        name: 'html_content',
        type: 'string',
        description: `Valid HTML content. Automatically converted to plain text. Supports Liquid and conditional sections. Only a {% %} tag that is not valid, or a condition that is not valid, returns 422. ${whenLive}`,
    },
];
</script>

<template>
    <section class="mb-10">
        <h2 class="mb-4 text-2xl font-bold">Liquid and conditional sections</h2>
        <p class="mb-4 text-muted-foreground">
            The subject, preview text and HTML body of each variant support
            Liquid: <code>&#123;&#123; name &#125;&#125;</code> placeholders,
            filters, and tags such as <code>&#123;% if %&#125;</code> and
            <code>&#123;% for %&#125;</code>. To show a part of the body only to
            some contacts, put it in a
            <code>&lt;div data-bm-condition='…'&gt;</code>. The value is a JSON
            list of audience filters, or <code>{"segment_id": n}</code>.
        </p>
        <ul class="list-disc space-y-2 pl-6 text-muted-foreground">
            <li>
                Only a <code>&#123;% %&#125;</code> tag that is not valid, or a
                condition that is not valid, returns 422. Other text saves and
                sends the old way. A condition that refers to a tag, list, topic
                or segment that does not exist also returns 422.
            </li>
            <li>
                If a tag, list or topic is deleted after the save, a condition
                in mode any skips it, and the other values still count. In mode
                all or none, the deleted value hides the section. If the segment
                is deleted or archived, the section is hidden.
            </li>
            <li>
                If BYOMailer cannot read the structure of a section, that email
                fails and the other emails still go out.
            </li>
            <li>
                A newsletter with Liquid or a conditional section sends one
                email for each contact. It sends more slowly than a plain
                newsletter.
            </li>
            <li>
                The
                <a
                    href="/documentation/guides/email-templates"
                    class="font-medium text-primary hover:underline"
                    >Email Templates guide</a
                >
                gives examples and the limits.
            </li>
        </ul>
    </section>
</template>
