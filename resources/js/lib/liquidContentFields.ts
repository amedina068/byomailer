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
