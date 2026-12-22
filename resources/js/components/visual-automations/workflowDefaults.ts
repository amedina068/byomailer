/**
 * The default data of new nodes. A new action never defaults to
 * "Unsubscribe contact": with no tag, list or sequence, it starts as
 * "Add tag" with no target, and the node asks the user to make a tag.
 */
import type { WorkflowNode } from './layoutWorkflow';
import type {
    ActionType,
    ConditionBranchType,
    SelectOption,
    TriggerType,
    WorkflowNodeType,
} from './types';
import type { Workflow } from './workflowGraph';

export interface Catalogs {
    lists: SelectOption[];
    tags: SelectOption[];
    topics: SelectOption[];
    sequences: SelectOption[];
    /** The other visual automations of the account. */
    automations?: SelectOption[];
    segments?: SelectOption[];
}

export type TargetKind =
    'list' | 'tag' | 'topic' | 'sequence' | 'automation' | 'segment';

/** The kind of target that a trigger, action or condition type needs. */
export function targetKind(type: string): TargetKind | null {
    switch (type) {
        case 'contact_added_to_list':
        case 'removed_from_list':
        case 'add_list':
        case 'remove_list':
        case 'in_list':
        case 'not_in_list':
            return 'list';
        case 'tag_added':
        case 'removed_tag':
        case 'add_tag':
        case 'remove_tag':
        case 'has_tag':
        case 'not_has_tag':
            return 'tag';
        case 'subscribed_to_topic':
        case 'not_subscribed_to_topic':
            return 'topic';
        case 'added_to_sequence':
        case 'sequence_finished':
        case 'add_sequence':
        case 'in_sequence':
        case 'not_in_sequence':
        case 'remove_from_sequence':
        case 'opened_email':
        case 'clicked_email':
            return 'sequence';
        case 'start_automation':
            return 'automation';
        case 'in_segment':
        case 'not_in_segment':
            return 'segment';
        default:
            return null;
    }
}

const CATALOG_OF: Record<TargetKind, keyof Catalogs> = {
    list: 'lists',
    tag: 'tags',
    topic: 'topics',
    sequence: 'sequences',
    automation: 'automations',
    segment: 'segments',
};

/** The catalog of the targets of each trigger, action or condition type. */
export function optionsFor(type: string, catalogs: Catalogs): SelectOption[] {
    const kind = targetKind(type);

    return kind ? (catalogs[CATALOG_OF[kind]] ?? []) : [];
}

/** The id of the first target of a type, or null. */
export const firstValueFor = (
    type: string,
    catalogs: Catalogs,
): number | null => optionsFor(type, catalogs)[0]?.id ?? null;

const firstWithOptions = <T extends string>(
    types: T[],
    catalogs: Catalogs,
): T => types.find((t) => optionsFor(t, catalogs).length) ?? types[0];

export const defaultTriggerType = (catalogs: Catalogs): TriggerType =>
    firstWithOptions<TriggerType>(
        ['contact_added_to_list', 'tag_added', 'added_to_sequence'],
        catalogs,
    );

export const defaultActionType = (catalogs: Catalogs): ActionType =>
    firstWithOptions<ActionType>(
        ['add_tag', 'add_list', 'add_sequence'],
        catalogs,
    );

export const defaultConditionType = (catalogs: Catalogs): ConditionBranchType =>
    firstWithOptions<ConditionBranchType>(
        ['has_tag', 'in_list', 'subscribed_to_topic', 'in_sequence'],
        catalogs,
    );

const newId = (prefix: string): string =>
    `${prefix}-${crypto.randomUUID().slice(0, 12)}`;

export const newEdgeId = (): string => newId('edge');

/**
 * A new node with the default data of its type. `data` replaces some of
 * the defaults, for example `{ action_type: 'send_email', value: null }`.
 */
export function createNode(
    type: WorkflowNodeType,
    catalogs: Catalogs,
    id: string = newId(type),
    data: Record<string, unknown> = {},
): WorkflowNode {
    const node = defaultNode(type, catalogs, id);

    return { ...node, data: { ...node.data, ...data } };
}

function defaultNode(
    type: WorkflowNodeType,
    catalogs: Catalogs,
    id: string,
): WorkflowNode {
    const position = { x: 0, y: 0 };

    switch (type) {
        case 'trigger': {
            const t = defaultTriggerType(catalogs);
            const data = { trigger_type: t, value: firstValueFor(t, catalogs) };
            return { id, type, position, data };
        }
        case 'action': {
            const a = defaultActionType(catalogs);
            const data = { action_type: a, value: firstValueFor(a, catalogs) };
            return { id, type, position, data };
        }
        case 'delay':
            return { id, type, position, data: { duration: 1, unit: 'days' } };
        default: {
            const c = defaultConditionType(catalogs);
            const data = {
                condition_type: c,
                value: firstValueFor(c, catalogs),
            };
            return { id, type: 'condition', position, data };
        }
    }
}

export function buildDefaultWorkflow(catalogs: Catalogs): Workflow {
    return {
        nodes: [
            createNode('trigger', catalogs, 'trigger-1'),
            createNode('action', catalogs, 'action-1'),
        ],
        edges: [{ id: 'edge-1', source: 'trigger-1', target: 'action-1' }],
    };
}

export interface AddableStep {
    key: string;
    type: Exclude<WorkflowNodeType, 'trigger'>;
    title: string;
    description: string;
    /** The data that replaces the defaults of the new node. */
    data?: Record<string, unknown>;
}

/** The steps of the "Add next step" dialog of the builder. */
export const ADDABLE_STEPS: AddableStep[] = [
    {
        key: 'action',
        type: 'action',
        title: 'Action',
        description: 'Add, remove, or unsubscribe contacts automatically.',
    },
    {
        key: 'send_email',
        type: 'action',
        title: 'Send email',
        description:
            'Send one email to the contact, with numbers for each step.',
        data: { action_type: 'send_email', value: null },
    },
    {
        key: 'delay',
        type: 'delay',
        title: 'Delay',
        description: 'Pause the workflow for minutes, hours, or days.',
    },
    {
        key: 'condition',
        type: 'condition',
        title: 'Condition',
        description:
            'Split contacts by membership, engagement, attributes, segments or a percent.',
    },
];
