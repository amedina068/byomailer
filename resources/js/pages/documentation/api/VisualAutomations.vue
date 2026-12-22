<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

import EndpointCard from '@/components/documentation/EndpointCard.vue';
import type { Endpoint } from '@/components/documentation/EndpointCard.vue';
import type { Field } from '@/components/documentation/FieldList.vue';
import { useDocumentationSidebar } from '@/composables/useDocumentationSidebar';
import DocumentationLayout from '@/layouts/documentation/DocumentationLayout.vue';

const idParam: Field[] = [
    {
        name: 'visualAutomationId',
        type: 'integer',
        required: true,
        description: 'The ID of the visual automation.',
    },
];

const reentryFields: Field[] = [
    {
        name: 'reentry',
        type: 'string',
        description:
            '"never" (the default): a contact enters one time only. "after_exit": a contact can enter again after the earlier run ends.',
    },
    {
        name: 'reentry_wait_days',
        type: 'integer',
        description:
            'Only for "after_exit": the minimum number of days since the earlier run ended, from 0 to 365. Null or 0 means at once. A save of "never" clears it.',
    },
];

const automationFields: Field[] = [
    { name: 'id', type: 'integer', description: 'The visual automation ID.' },
    { name: 'name', type: 'string', description: 'The name.' },
    { name: 'status', type: 'string', description: '"draft" or "live".' },
    {
        name: 'workflow',
        type: 'object',
        description:
            'The workflow graph: "nodes" and "edges", and the optional "goals" and "exit_conditions".',
    },
    ...reentryFields,
    {
        name: 'enrollments_count',
        type: 'integer',
        description: 'The number of contacts that entered the automation.',
    },
    {
        name: 'active_enrollments_count',
        type: 'integer',
        description: 'The number of contacts in the automation now.',
    },
    {
        name: 'created_at',
        type: 'string',
        description: 'ISO 8601 creation timestamp.',
    },
    {
        name: 'updated_at',
        type: 'string',
        description: 'ISO 8601 timestamp of the last change.',
    },
    {
        name: 'project_ids',
        type: 'array',
        description: 'The IDs of the projects of the automation.',
    },
];

const workflowField: Field = {
    name: 'workflow',
    type: 'object',
    description: 'The whole workflow graph. It replaces the stored workflow.',
    children: [
        {
            name: 'nodes',
            type: 'array',
            required: true,
            description:
                'The steps. Each step has an "id", a "type" (trigger, action, condition or delay), a "position" ({x, y} on the canvas) and "data". A trigger has "trigger_type" and an optional "value". An action has "action_type" and a "value". A condition has "condition_type" and a "value". A delay has "duration" and "unit" (minutes, hours or days). A workflow has 1 to 5 triggers. Each trigger is an entry point with its own path.',
        },
        {
            name: 'edges',
            type: 'array',
            required: true,
            description:
                'The connections. Each connection has an "id", a "source" and a "target" node id. A connection from a condition has "sourceHandle" set to "yes" or "no". Each step has at most one step before it, and the graph has no loop.',
        },
        {
            name: 'goals',
            type: 'array',
            description:
                'Optional, up to 10 rules. Each rule has a "type" (has_tag, in_list, subscribed_to_topic or in_sequence) and a "value" (the record id). A contact that meets a goal leaves the automation as converted. The engine checks the rules before each step and each minute, also during a delay.',
        },
        {
            name: 'exit_conditions',
            type: 'array',
            description:
                'Optional, up to 10 rules with the same shape as "goals". A contact that meets an exit condition leaves the automation. If a contact meets a goal and an exit condition, the goal wins.',
        },
    ],
};

const workflowExample = {
    nodes: [
        {
            id: 'trigger-1',
            type: 'trigger',
            position: { x: 0, y: 0 },
            data: { trigger_type: 'contact_added_to_list', value: 1 },
        },
        {
            id: 'delay-1',
            type: 'delay',
            position: { x: 0, y: 200 },
            data: { duration: 2, unit: 'days' },
        },
        {
            id: 'action-1',
            type: 'action',
            position: { x: 0, y: 400 },
            data: { action_type: 'add_tag', value: 3 },
        },
    ],
    edges: [
        { id: 'edge-1', source: 'trigger-1', target: 'delay-1' },
        { id: 'edge-2', source: 'delay-1', target: 'action-1' },
    ],
    goals: [{ type: 'has_tag', value: 5 }],
    exit_conditions: [{ type: 'in_list', value: 9 }],
};

const automationExample = {
    id: 4,
    name: 'Welcome flow',
    status: 'draft',
    workflow: workflowExample,
    reentry: 'never',
    reentry_wait_days: null,
    enrollments_count: 0,
    active_enrollments_count: 0,
    created_at: '2026-12-01T10:00:00.000000Z',
    updated_at: '2026-12-01T10:00:00.000000Z',
    project_ids: [2],
};

const emailFields: Field[] = [
    { name: 'id', type: 'integer', description: 'The id of the email.' },
    {
        name: 'node_id',
        type: 'string',
        description: 'The id of the send_email step.',
    },
    { name: 'subject', type: 'string|null', description: 'The subject line.' },
    {
        name: 'html_content',
        type: 'string|null',
        description: 'The body as HTML.',
    },
    {
        name: 'sender',
        type: 'object|null',
        description: 'The email, the name and the verified flag of the sender.',
    },
    {
        name: 'stats',
        type: 'object',
        description:
            'The contacts that got each event: sent, delivered, opened, clicked, bounced, unsubscribed and failed.',
    },
];

const emailExample = {
    id: 7,
    node_id: 'action-2',
    subject: 'Welcome, {{ name }}',
    preview_text: null,
    html_content: '<p>Hello</p>',
    template_slot_content: null,
    email_identity_id: 3,
    email_template_id: null,
    sender: { email: 'hello@example.com', name: 'Example', verified: true },
    stats: {
        sent: 120,
        delivered: 118,
        opened: 64,
        clicked: 21,
        bounced: 2,
        unsubscribed: 1,
        failed: 3,
    },
};

const endpoints: Endpoint[] = [
    {
        method: 'GET',
        path: '/api/v1/visual-automations',
        description:
            'Get the visual automations of the client, newest first. Cursor-paginated (per_page default 25, max 100, cursor for the next or previous page). Filter with ?status=draft or ?status=live.',
        responseFields: [
            ...automationFields,
            {
                name: 'meta',
                type: 'object',
                description:
                    'Cursor pagination metadata (path, per_page, next_cursor, prev_cursor).',
            },
        ],
        response: {
            status: 200,
            body: {
                data: [
                    {
                        ...automationExample,
                        status: 'live',
                        enrollments_count: 120,
                        active_enrollments_count: 8,
                    },
                ],
                meta: {
                    path: 'https://mail.example.com/api/v1/visual-automations',
                    per_page: 25,
                    next_cursor: null,
                    prev_cursor: null,
                },
            },
        },
    },
    {
        method: 'GET',
        path: '/api/v1/visual-automations/{visualAutomationId}',
        description: 'Get one visual automation with its whole workflow graph.',
        pathParams: idParam,
        responseFields: automationFields,
        response: { status: 200, body: { data: automationExample } },
    },
    {
        method: 'POST',
        path: '/api/v1/visual-automations',
        description:
            'Create a draft visual automation. The workflow gets the same checks as in the dashboard, and each record id must belong to your account. A draft enrolls no contact. A 422 response names the path of each field with a problem, for example "workflow.nodes.2.data.value".',
        bodyFields: [
            {
                name: 'name',
                type: 'string',
                required: true,
                description: 'The name. Max 255 characters.',
            },
            { ...workflowField, required: true },
            ...reentryFields,
            {
                name: 'project_ids',
                type: 'array',
                description: 'Optional. The IDs of projects of your account.',
            },
        ],
        responseFields: automationFields,
        requestExample: {
            name: 'Welcome flow',
            workflow: workflowExample,
            reentry: 'after_exit',
            reentry_wait_days: 30,
            project_ids: [2],
        },
        response: {
            status: 201,
            body: {
                data: {
                    ...automationExample,
                    reentry: 'after_exit',
                    reentry_wait_days: 30,
                },
            },
        },
    },
    {
        method: 'PATCH',
        path: '/api/v1/visual-automations/{visualAutomationId}',
        description:
            'Change the fields that you send. A field that you do not send keeps its value. A live automation cannot be changed: the response is 422. Pause it with the status endpoint first. Only project_ids can change on a live automation.',
        pathParams: idParam,
        bodyFields: [
            {
                name: 'name',
                type: 'string',
                description: 'The new name. Max 255 characters.',
            },
            workflowField,
            ...reentryFields,
            {
                name: 'project_ids',
                type: 'array',
                description:
                    'The IDs of projects of your account. Replaces the current projects.',
            },
        ],
        responseFields: automationFields,
        requestExample: { name: 'Welcome flow v2' },
        response: {
            status: 200,
            body: { data: { ...automationExample, name: 'Welcome flow v2' } },
        },
    },
    {
        method: 'PATCH',
        path: '/api/v1/visual-automations/{visualAutomationId}/status',
        description:
            'Set status to "live" to switch the automation on, or to "draft" to pause it. Before it goes live, the stored workflow gets the dashboard checks: the save rules, a step after the trigger, and a live sequence in each add_sequence step. If a check fails, the response is 422 and errors.status lists the problems. A paused automation enrolls no contact, and the contacts in it wait at their step.',
        pathParams: idParam,
        bodyFields: [
            {
                name: 'status',
                type: 'string',
                required: true,
                description: '"live" or "draft".',
            },
        ],
        responseFields: automationFields,
        requestExample: { status: 'live' },
        response: {
            status: 200,
            body: { data: { ...automationExample, status: 'live' } },
        },
    },
    {
        method: 'DELETE',
        path: '/api/v1/visual-automations/{visualAutomationId}',
        description:
            'Delete the automation. The contacts in it stop at their current step. If another automation starts this automation, the response is 422 and errors.automation names it. Remove that start_automation step first.',
        pathParams: idParam,
        response: { status: 204, body: {} },
    },
    {
        method: 'POST',
        path: '/api/v1/visual-automations/{visualAutomationId}/trigger',
        description:
            'Start a live automation for one contact through its first API trigger. Send contact_id or an exact email, not both. The response is 201 when the contact enters now. It is 200 with enrolled false when the contact is in the automation, or when the re-entry setting does not let it enter again. The limit is 60 requests each minute for each user.',
        pathParams: idParam,
        bodyFields: [
            {
                name: 'contact_id',
                type: 'integer',
                description: 'The ID of the contact. Send this or email.',
            },
            {
                name: 'email',
                type: 'string',
                description:
                    'The exact email of the contact. Send this or contact_id.',
            },
        ],
        requestExample: { contact_id: 12 },
        response: {
            status: 201,
            body: {
                data: {
                    enrolled: true,
                    enrollment_id: 31,
                    contact_id: 12,
                    visual_automation_id: 4,
                },
            },
        },
    },
    {
        method: 'GET',
        path: '/api/v1/visual-automations/{visualAutomationId}/emails',
        description:
            'Return the email of each send_email step, with its content, its sender and its numbers. Each number counts distinct contacts. A contact that entered the automation again counts one time.',
        pathParams: idParam,
        responseFields: emailFields,
        response: { status: 200, body: { data: [emailExample] } },
    },
    {
        method: 'PUT',
        path: '/api/v1/visual-automations/{visualAutomationId}/emails/{nodeId}',
        description:
            'Create or change the email of the send_email step nodeId. The step does not have to be in the saved workflow yet. A field that you do not send keeps its value. Then put the returned id in the value of the step and save the workflow. The response is 201 for a new email and 200 for a changed email. A live automation returns 422.',
        pathParams: [
            ...idParam,
            {
                name: 'nodeId',
                type: 'string',
                required: true,
                description:
                    'The id of the send_email step, for example "action-2".',
            },
        ],
        bodyFields: [
            {
                name: 'subject',
                type: 'string',
                description: 'The subject line.',
            },
            {
                name: 'preview_text',
                type: 'string',
                description: 'The text that mail apps show after the subject.',
            },
            {
                name: 'html_content',
                type: 'string',
                description:
                    'The body as HTML. Send this or markdown_content. Put {{ unsubscribe_url }} in a link.',
            },
            {
                name: 'markdown_content',
                type: 'string',
                description: 'The body as Markdown. Send this or html_content.',
            },
            {
                name: 'email_identity_id',
                type: 'integer',
                description:
                    'The sender. It must be verified before the automation goes live.',
            },
        ],
        responseFields: emailFields,
        requestExample: {
            subject: 'Welcome, {{ name }}',
            markdown_content: 'Hello\n\n[Unsubscribe]({{ unsubscribe_url }})',
            email_identity_id: 3,
        },
        response: { status: 201, body: { data: emailExample } },
    },
];

const { activeSection, sidebarItems } = useDocumentationSidebar(
    'api-visual-automations',
);
</script>

<template>
    <Head title="Visual Automations API: Build Workflows">
        <meta
            head-key="description"
            name="description"
            content="BYOMailer Visual Automations API reference. Create, update, activate, pause and delete workflow automations with triggers, actions, delays and conditions."
        />
    </Head>

    <DocumentationLayout
        :active-section="activeSection"
        :sidebar-items="sidebarItems"
    >
        <div class="mb-8">
            <h1 class="text-4xl font-bold tracking-tight">
                Visual Automations
            </h1>
            <p class="mt-4 text-lg text-muted-foreground">
                A visual automation is a workflow graph: 1 to 5 triggers, then
                actions, delays and yes or no conditions. A new automation is a
                draft. A live automation cannot be changed. Pause it with the
                status endpoint, change it, then switch it on again.
            </p>
        </div>

        <div class="space-y-10">
            <EndpointCard
                v-for="(endpoint, index) in endpoints"
                :key="index"
                :endpoint="endpoint"
                :id="`visual-automations-${index}`"
            />
        </div>
    </DocumentationLayout>
</template>
