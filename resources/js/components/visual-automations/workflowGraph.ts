/**
 * Pure edits of the workflow graph. The builder page calls these functions
 * and keeps the result as its new state. Each function returns new arrays
 * and does not change its arguments.
 */
import type { WorkflowEdge, WorkflowNode } from './layoutWorkflow';

export interface Workflow {
    nodes: WorkflowNode[];
    edges: WorkflowEdge[];
}

export type MakeEdgeId = () => string;

/**
 * Puts `node` on the edge `edgeId`. The old edge becomes two edges:
 * source → node and node → old target.
 *
 * A condition sends the old target to its "yes" branch. The engine follows
 * only the `yes` and `no` handles of a condition, so an edge with no handle
 * breaks the flow. The "no" branch of the new condition stays empty.
 */
export function insertNodeOnEdge(
    workflow: Workflow,
    edgeId: string,
    node: WorkflowNode,
    makeEdgeId: MakeEdgeId,
): Workflow | null {
    const edge = workflow.edges.find((e) => e.id === edgeId);

    if (!edge) {
        return null;
    }

    return {
        nodes: [...workflow.nodes, node],
        edges: [
            ...workflow.edges.filter((e) => e.id !== edgeId),
            {
                id: makeEdgeId(),
                source: edge.source,
                target: node.id,
                sourceHandle: edge.sourceHandle ?? null,
            },
            {
                id: makeEdgeId(),
                source: node.id,
                target: edge.target,
                sourceHandle: node.type === 'condition' ? 'yes' : null,
            },
        ],
    };
}

/** Adds `node` at the open handle `sourceHandle` of `sourceId`. */
export function appendNode(
    workflow: Workflow,
    sourceId: string,
    sourceHandle: string | null,
    node: WorkflowNode,
    makeEdgeId: MakeEdgeId,
): Workflow | null {
    const taken = workflow.edges.some(
        (e) =>
            e.source === sourceId && (e.sourceHandle ?? null) === sourceHandle,
    );

    if (taken) {
        return null;
    }

    return {
        nodes: [...workflow.nodes, node],
        edges: [
            ...workflow.edges,
            {
                id: makeEdgeId(),
                source: sourceId,
                target: node.id,
                sourceHandle,
            },
        ],
    };
}

/** The ids of all nodes under `nodeId`, in breadth-first order. */
export function descendantIds(edges: WorkflowEdge[], nodeId: string): string[] {
    const found: string[] = [];
    const seen = new Set<string>([nodeId]);
    const queue = [nodeId];

    while (queue.length) {
        const current = queue.shift()!;

        for (const edge of edges) {
            if (edge.source === current && !seen.has(edge.target)) {
                seen.add(edge.target);
                found.push(edge.target);
                queue.push(edge.target);
            }
        }
    }

    return found;
}

/** The node ids that a delete of `nodeId` removes, `nodeId` first. */
export function idsRemovedWith(workflow: Workflow, nodeId: string): string[] {
    const node = workflow.nodes.find((n) => n.id === nodeId);

    if (!node || node.type === 'trigger') {
        return [];
    }

    return node.type === 'condition'
        ? [nodeId, ...descendantIds(workflow.edges, nodeId)]
        : [nodeId];
}

/**
 * Removes a step. An action or a delay connects its parent to its child.
 * A condition removes its two branches too, because no single child can
 * take its place.
 */
export function removeNode(
    workflow: Workflow,
    nodeId: string,
    makeEdgeId: MakeEdgeId,
): Workflow {
    const removed = new Set(idsRemovedWith(workflow, nodeId));

    if (!removed.size) {
        return workflow;
    }

    const incoming = workflow.edges.find((e) => e.target === nodeId);
    const outgoing = workflow.edges.filter((e) => e.source === nodeId);

    const edges = workflow.edges.filter(
        (e) => !removed.has(e.source) && !removed.has(e.target),
    );

    if (removed.size === 1 && incoming && outgoing.length === 1) {
        edges.push({
            id: makeEdgeId(),
            source: incoming.source,
            target: outgoing[0].target,
            sourceHandle: incoming.sourceHandle ?? null,
        });
    }

    return {
        nodes: workflow.nodes.filter((n) => !removed.has(n.id)),
        edges,
    };
}

export interface DeleteImpact {
    /** The type of the step to delete. */
    type: string;
    /** The number of steps under a condition that the delete removes too. */
    stepsBelow: number;
    /** The contacts that are now at the removed steps. */
    contacts: number;
}

/** What a delete of `nodeId` removes, for the confirm dialog. */
export function deleteImpact(
    workflow: Workflow,
    nodeId: string,
    counts: Record<string, number>,
): DeleteImpact | null {
    const node = workflow.nodes.find((n) => n.id === nodeId);
    const ids = idsRemovedWith(workflow, nodeId);

    if (!node || !ids.length) {
        return null;
    }

    return {
        type: node.type,
        stepsBelow: ids.length - 1,
        contacts: ids.reduce((sum, id) => sum + (counts[id] ?? 0), 0),
    };
}

const plural = (count: number, one: string, many: string): string =>
    `${count} ${count === 1 ? one : many}`;

/** The title and the text of the confirm dialog for a delete. */
export function describeDelete(impact: DeleteImpact): {
    title: string;
    description: string;
} {
    const isCondition = impact.type === 'condition';
    const lines: string[] = [];

    if (isCondition && impact.stepsBelow > 0) {
        lines.push(
            `This also deletes the ${plural(impact.stepsBelow, 'step', 'steps')} under it, in the Yes and No branches.`,
        );
    } else if (!isCondition) {
        lines.push('The step before it connects to the step after it.');
    }

    if (impact.contacts > 0) {
        const where = impact.stepsBelow > 0 ? 'these steps' : 'this step';
        lines.push(
            `${plural(impact.contacts, 'contact is', 'contacts are')} at ${where} now.`,
        );
    }

    lines.push('The automation changes only when you save it.');

    return {
        title: isCondition ? 'Delete this condition?' : 'Delete this step?',
        description: lines.join(' '),
    };
}
