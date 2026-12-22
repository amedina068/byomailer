import type { Field } from '@/components/documentation/FieldList.vue';
import type { McpTool } from '@/types/mcp';

const idArgument: Field = {
    name: 'visual_automation_id',
    type: 'integer',
    required: true,
    description: 'The visual automation id from list-visual-automations.',
};

const summaryFields: Field[] = [
    { name: 'id', type: 'integer', description: 'Visual automation id.' },
    { name: 'name', type: 'string', description: 'The name.' },
    { name: 'status', type: 'string', description: '"draft" or "live".' },
    {
        name: 'enrolled_count',
        type: 'integer',
        description: 'All contacts that entered the automation.',
    },
    {
        name: 'active_count',
        type: 'integer',
        description: 'The contacts in the automation now.',
    },
    {
        name: 'reentry',
        type: 'string',
        description: '"never" or "after_exit".',
    },
    {
        name: 'reentry_wait_days',
        type: 'integer',
        description: 'The days to wait before a contact can enter again.',
    },
    {
        name: 'project_ids',
        type: 'array',
        description: 'The ids of the projects of the automation.',
    },
];

const definitionArguments: Field[] = [
    { name: 'name', type: 'string', description: 'The name.' },
    {
        name: 'workflow',
        type: 'object',
        description:
            'The whole workflow graph: "nodes" (id, type, position, data) and "edges" (id, source, target, and sourceHandle "yes" or "no" from a condition). The optional "goals" and "exit_conditions" lists each hold up to 10 rules ({type, value}, with has_tag, in_list, subscribed_to_topic or in_sequence). A contact that meets a rule leaves the automation, and a goal wins over an exit condition. It replaces the stored workflow. view-visual-automation-options lists the node types, the rule types and their settings.',
    },
    {
        name: 'reentry',
        type: 'string',
        description:
            'Optional. "never" (the default): a contact enters one time only. "after_exit": a contact can enter again after the earlier run ends. If you do not send it, the stored setting stays.',
    },
    {
        name: 'reentry_wait_days',
        type: 'integer',
        description:
            'Optional. Only for "after_exit": the minimum number of days since the earlier run ended, from 0 to 365. A save of "never" clears it.',
    },
];

const workflowExample = {
    nodes: [
        {
            id: 'trigger-1',
            type: 'trigger',
            position: { x: 0, y: 0 },
            data: { trigger_type: 'tag_added', value: 12 },
        },
        {
            id: 'action-1',
            type: 'action',
            position: { x: 0, y: 200 },
            data: { action_type: 'add_list', value: 3 },
        },
    ],
    edges: [{ id: 'edge-1', source: 'trigger-1', target: 'action-1' }],
    goals: [{ type: 'has_tag', value: 15 }],
};

const summaryExample = {
    id: 9,
    name: 'VIP welcome',
    status: 'draft',
    reentry: 'never',
    reentry_wait_days: null,
    enrolled_count: 0,
    active_count: 0,
    project_ids: [],
};

/** The MCP tools for visual automations. */
export const visualAutomationTools: McpTool[] = [
    {
        id: 'tool-list-visual-automations',
        name: 'list-visual-automations',
        description:
            'List the visual automations of the account, newest first, with their status and counts. Send next_before_id as before_id to read the next page.',
        arguments: [
            {
                name: 'status',
                type: 'string',
                description: 'Optional filter: "draft" or "live".',
            },
            {
                name: 'search',
                type: 'string',
                description: 'Optional search against the name.',
            },
            {
                name: 'limit',
                type: 'integer',
                description: 'Maximum items to return (1-100, default 25).',
            },
            {
                name: 'before_id',
                type: 'integer',
                description: 'Return only items with an id below this value.',
            },
        ],
        returns: [
            {
                name: 'visual_automations',
                type: 'array',
                description: 'The automations, newest first.',
                children: summaryFields,
            },
            {
                name: 'has_more',
                type: 'boolean',
                description: 'true when another page exists.',
            },
            {
                name: 'next_before_id',
                type: 'integer|null',
                description: 'The before_id of the next page.',
            },
        ],
        exampleResult: {
            visual_automations: [summaryExample],
            count: 1,
            has_more: false,
            next_before_id: null,
        },
    },
    {
        id: 'tool-visual-automation-details',
        name: 'visual-automation-details',
        description:
            'Show one visual automation: the workflow graph, each step in plain words with the record names, and the number of contacts at each step now.',
        arguments: [idArgument],
        returns: [
            ...summaryFields,
            {
                name: 'steps',
                type: 'array',
                description:
                    'Each node with its step number, kind, record (type, id, name or null when deleted), description, next steps and contacts_now.',
            },
            {
                name: 'contacts_now',
                type: 'integer',
                description: 'The contacts at any step now.',
            },
            {
                name: 'workflow',
                type: 'object',
                description: 'The stored workflow graph.',
            },
        ],
        exampleResult: {
            ...summaryExample,
            steps: [
                {
                    step: 1,
                    id: 'trigger-1',
                    type: 'trigger',
                    kind: 'tag_added',
                    value: 12,
                    record: { type: 'tag', id: 12, name: 'VIP' },
                    description:
                        'Step 1 (Trigger): When the tag "VIP" (#12) is added to a contact. Then step 2.',
                    next: [{ step: 2, node_id: 'action-1', branch: null }],
                    contacts_now: 0,
                },
            ],
            contacts_now: 0,
            workflow: workflowExample,
        },
    },
    {
        id: 'tool-view-visual-automation-options',
        name: 'view-visual-automation-options',
        description:
            'Describe the node types, the trigger, action and condition kinds, the keys of the node "data" object, the graph rules, the goals and exit conditions, an example workflow, and the tags, lists, topics, sequences and segments of the account with their ids.',
        arguments: [],
        returns: [
            {
                name: 'node_types',
                type: 'array',
                description:
                    'Each node type with its kind field and its kinds.',
            },
            {
                name: 'data_fields',
                type: 'object',
                description:
                    'Each key of the node "data" object with its rules.',
            },
            {
                name: 'goals_and_exit_conditions',
                type: 'object',
                description:
                    'The workflow keys "goals" and "exit_conditions", the limit of rules for each, and each rule type with the record that its value points to.',
            },
            {
                name: 'graph_rules',
                type: 'array',
                description: 'The rules of a valid workflow.',
            },
            {
                name: 'example_workflow',
                type: 'object',
                description: 'A valid workflow to start from.',
            },
            {
                name: 'available',
                type: 'object',
                description:
                    'The tags, lists, topics, sequences and segments with ids.',
            },
        ],
        exampleResult: {
            node_types: [
                {
                    type: 'delay',
                    kind_field: null,
                    kinds: [],
                },
            ],
            available: {
                tags: [{ id: 12, name: 'VIP' }],
                lists: [{ id: 3, name: 'Customers' }],
            },
        },
    },
    {
        id: 'tool-create-visual-automation',
        name: 'create-visual-automation',
        description:
            'Save a new visual automation as a draft, with the same checks as the dashboard. If a check fails, nothing is saved and the error names each step with a problem.',
        arguments: definitionArguments.map((field) => ({
            ...field,
            required: !field.name.startsWith('reentry'),
        })),
        returns: [
            ...summaryFields,
            {
                name: 'workflow',
                type: 'object',
                description: 'The saved workflow.',
            },
        ],
        exampleResult: {
            ...summaryExample,
            workflow: workflowExample,
            message:
                'Draft visual automation #9 created. Switch it on with set-visual-automation-status after the user confirms.',
        },
    },
    {
        id: 'tool-update-visual-automation',
        name: 'update-visual-automation',
        description:
            'Change the name, the workflow or the re-entry setting of a draft. A live automation cannot be changed: pause it with set-visual-automation-status first.',
        arguments: [idArgument, ...definitionArguments],
        returns: [
            ...summaryFields,
            {
                name: 'workflow',
                type: 'object',
                description: 'The saved workflow.',
            },
        ],
        exampleResult: {
            ...summaryExample,
            name: 'VIP welcome v2',
            workflow: workflowExample,
            message: 'Draft visual automation #9 updated.',
        },
    },
    {
        id: 'tool-set-visual-automation-status',
        name: 'set-visual-automation-status',
        description:
            'Switch a visual automation on or off. The first call returns a preview and saves nothing. After the user confirms, call it again with confirm_live set to true. If the activation check fails, the error lists each problem.',
        arguments: [
            idArgument,
            {
                name: 'status',
                type: 'string',
                required: true,
                description: '"live" or "draft".',
            },
            {
                name: 'confirm_live',
                type: 'boolean',
                description:
                    'Leave it out to get a preview. Set it to true only after the user confirms the preview.',
            },
        ],
        returns: [
            ...summaryFields,
            {
                name: 'target_sequences',
                type: 'array',
                description:
                    'Only in a preview: the sequences that the automation adds contacts to.',
            },
            {
                name: 'effects',
                type: 'array',
                description:
                    'Only in a preview: what the change does to contacts.',
            },
            {
                name: 'warnings',
                type: 'array',
                description: 'Only in a preview: things to show the user.',
            },
            {
                name: 'applied',
                type: 'boolean',
                description:
                    'false for a preview. true when the change is saved.',
            },
            {
                name: 'message',
                type: 'string',
                description: 'What happened, or the next step.',
            },
        ],
        exampleResult: {
            ...summaryExample,
            status: 'live',
            applied: true,
            message: 'Visual automation #9 activated.',
        },
    },
    {
        id: 'tool-visual-automation-emails',
        name: 'visual-automation-emails',
        description:
            'Show the send_email steps of one visual automation, in workflow order, with the subject and the numbers of each step, and the content and the sender of each email. Each number counts distinct contacts.',
        arguments: [idArgument],
        returns: [
            {
                name: 'steps',
                type: 'array',
                description:
                    'One row for each send_email step: node_id, step, email_id, subject and stats (sent, delivered, opened, clicked, bounced, unsubscribed and failed).',
            },
            {
                name: 'emails',
                type: 'array',
                description:
                    'The emails with their subject, content, sender and stats.',
            },
        ],
        exampleResult: {
            visual_automation_id: 9,
            status: 'live',
            steps: [
                {
                    node_id: 'action-2',
                    step: 2,
                    email_id: 7,
                    subject: 'Welcome, {{ name }}',
                    stats: {
                        sent: 120,
                        delivered: 118,
                        opened: 64,
                        clicked: 21,
                        bounced: 2,
                        unsubscribed: 1,
                        failed: 3,
                    },
                },
            ],
        },
    },
    {
        id: 'tool-save-visual-automation-email',
        name: 'save-visual-automation-email',
        description:
            'Create or change the email of a send_email step of a draft. The step does not have to be in the saved workflow yet. Then put the returned id in the value of the step and save the workflow with update-visual-automation. A live automation cannot be changed.',
        arguments: [
            idArgument,
            {
                name: 'node_id',
                type: 'string',
                required: true,
                description:
                    'The id of the send_email step, for example "action-2".',
            },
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
                name: 'markdown_content',
                type: 'string',
                description:
                    'The body as Markdown. Send this or html_content. Put {{ unsubscribe_url }} in a link.',
            },
            {
                name: 'html_content',
                type: 'string',
                description: 'The body as HTML. Send this or markdown_content.',
            },
            {
                name: 'email_identity_id',
                type: 'integer',
                description:
                    'The sender. It must be verified before the automation goes live.',
            },
        ],
        returns: [
            {
                name: 'id',
                type: 'integer',
                description: 'The id of the email.',
            },
            {
                name: 'node_id',
                type: 'string',
                description: 'The id of the step.',
            },
            {
                name: 'message',
                type: 'string',
                description: 'The next step.',
            },
        ],
        exampleResult: {
            id: 7,
            node_id: 'action-2',
            subject: 'Welcome, {{ name }}',
            message:
                'Email #7 of step "action-2" saved. Put 7 in the "value" of that send_email step, then save the workflow with update-visual-automation.',
        },
    },
];
