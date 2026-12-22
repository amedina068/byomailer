/**
 * The save rules of a workflow, and the map from validation errors to the
 * nodes of the canvas. The keys match the keys of the server, for example
 * `workflow.nodes.2.data.value`, so one map shows the errors of the browser
 * check and the errors of the server.
 */
import { actionNeedsValue, actionSettingErrors } from './actionSettings';
import {
    conditionFieldErrors,
    conditionValueIsOptional,
} from './conditionRules';
import { isGoalRuleKey } from './goalRules';
import { linkTriggerErrors } from './linkTrigger';
import type { Workflow } from './workflowGraph';

export type DelayUnit = 'minutes' | 'hours' | 'days';

/** The most triggers of one workflow. Each trigger is an entry point. */
export const MAX_TRIGGERS = 5;

export const TRIGGER_COUNT_MESSAGE = `A workflow must have 1 to ${MAX_TRIGGERS} triggers.`;

/** The longest delay is 365 days in each unit. */
export const DELAY_LIMITS: Record<DelayUnit, number> = {
    minutes: 525600,
    hours: 8760,
    days: 365,
};

export const delayLimit = (unit: string | undefined): number =>
    DELAY_LIMITS[(unit ?? 'days') as DelayUnit] ?? DELAY_LIMITS.days;

/** Makes a whole number from 1 to the limit of the unit. */
export function clampDelay(value: number, unit: string | undefined): number {
    if (!Number.isFinite(value)) {
        return 1;
    }

    return Math.min(delayLimit(unit), Math.max(1, Math.round(value)));
}

/**
 * An action or a condition needs a tag, list, topic, sequence or segment.
 * The engagement, attribute and random split conditions need none.
 */
export function needsValue(
    type: string,
    data: Record<string, unknown>,
): boolean {
    if (type === 'condition') {
        return !conditionValueIsOptional(data.condition_type);
    }

    return type === 'action' && actionNeedsValue(data.action_type);
}

/** The errors that the browser can find before it sends the workflow. */
export function clientWorkflowErrors(
    workflow: Workflow,
): Record<string, string> {
    const errors: Record<string, string> = {};
    const triggers = workflow.nodes.filter((n) => n.type === 'trigger').length;

    if (triggers < 1 || triggers > MAX_TRIGGERS) {
        errors['workflow.nodes'] = TRIGGER_COUNT_MESSAGE;
    }

    workflow.nodes.forEach((node, index) => {
        const data = node.data ?? {};

        if (needsValue(node.type, data) && data.value == null) {
            errors[`workflow.nodes.${index}.data.value`] =
                'Select a target for this step.';
        }

        if (node.type === 'trigger') {
            for (const [field, message] of Object.entries(
                linkTriggerErrors(data),
            )) {
                errors[`workflow.nodes.${index}.data.${field}`] = message;
            }
        }

        if (node.type === 'action') {
            for (const [field, message] of Object.entries(
                actionSettingErrors(data),
            )) {
                errors[`workflow.nodes.${index}.data.${field}`] = message;
            }
        }

        if (node.type === 'condition') {
            for (const [field, message] of Object.entries(
                conditionFieldErrors(data),
            )) {
                errors[`workflow.nodes.${index}.data.${field}`] = message;
            }
        }

        if (node.type === 'delay') {
            const duration = Number(data.duration);
            const max = delayLimit(data.unit as string | undefined);

            if (!Number.isInteger(duration) || duration < 1 || duration > max) {
                errors[`workflow.nodes.${index}.data.duration`] =
                    `Enter a whole number from 1 to ${max}.`;
            }
        }
    });

    return errors;
}

export interface WorkflowErrors {
    /** The messages for each node id. */
    byNode: Record<string, string[]>;
    /** The messages that belong to no node. */
    general: string[];
    /** The first node of the payload that has an error. */
    firstNodeId: string | null;
}

const NODE_KEY = /^workflow\.nodes\.(\d+)(\.|$)/;
const EDGE_KEY = /^workflow\.edges\.(\d+)(\.(\w+))?/;

/** A target error (a join, an edge into the trigger) belongs to the target. */
const edgeNodeId = (
    sent: Workflow,
    index: number,
    field: string | undefined,
): string | undefined => {
    const edge = sent.edges[index];
    return field === 'target' ? edge?.target : edge?.source;
};

/** Removes the long field path from a default Laravel message. */
const readable = (message: string): string =>
    message.replace(/workflow\.(nodes|edges)\.\d+\.(data\.)?/g, '');

/**
 * Puts each `workflow.nodes.N.*` error on node N of the payload that the
 * page sent. A `workflow.edges.N.target` error goes to the target node of
 * edge N. Each other `workflow.edges.N.*` error goes to its source node.
 */
export function mapWorkflowErrors(
    errors: Record<string, string | undefined>,
    sent: Workflow,
): WorkflowErrors {
    const byNode: Record<string, string[]> = {};
    const general: string[] = [];
    let firstIndex = Number.POSITIVE_INFINITY;

    const add = (nodeId: string | undefined, message: string): boolean => {
        const index = sent.nodes.findIndex((n) => n.id === nodeId);

        if (!nodeId || index === -1) {
            return false;
        }

        byNode[nodeId] = [...new Set([...(byNode[nodeId] ?? []), message])];
        firstIndex = Math.min(firstIndex, index);

        return true;
    };

    for (const [key, raw] of Object.entries(errors)) {
        // The goals panel shows the errors of the goals and exit conditions.
        if (!raw || !key.startsWith('workflow') || isGoalRuleKey(key)) {
            continue;
        }

        const message = readable(raw);
        const node = key.match(NODE_KEY);
        const edge = key.match(EDGE_KEY);
        const placed = node
            ? add(sent.nodes[Number(node[1])]?.id, message)
            : edge
              ? add(edgeNodeId(sent, Number(edge[1]), edge[3]), message)
              : false;

        if (!placed && !general.includes(message)) {
            general.push(message);
        }
    }

    return {
        byNode,
        general,
        firstNodeId: sent.nodes[firstIndex]?.id ?? null,
    };
}

/**
 * Gives a handle to each condition edge that has none. An older bug saved
 * such edges, and the engine does not follow them. The edge takes the free
 * branch: "yes" first, then "no".
 */
export function repairConditionHandles(workflow: Workflow): Workflow {
    const conditions = new Set(
        workflow.nodes.filter((n) => n.type === 'condition').map((n) => n.id),
    );
    const used = new Set(
        workflow.edges
            .filter((e) => conditions.has(e.source) && e.sourceHandle)
            .map((e) => `${e.source}:${e.sourceHandle}`),
    );

    const edges = workflow.edges.map((edge) => {
        if (!conditions.has(edge.source) || edge.sourceHandle) {
            return edge;
        }

        const free = ['yes', 'no'].find(
            (handle) => !used.has(`${edge.source}:${handle}`),
        );

        if (!free) {
            return edge;
        }

        used.add(`${edge.source}:${free}`);

        return { ...edge, sourceHandle: free };
    });

    return { nodes: workflow.nodes, edges };
}
