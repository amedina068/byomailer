import { describe, expect, it } from 'vitest';

import type { WorkflowNode } from '../layoutWorkflow';
import {
    appendNode,
    deleteImpact,
    describeDelete,
    insertNodeOnEdge,
    removeNode,
    type Workflow,
} from '../workflowGraph';

const node = (id: string, type: string): WorkflowNode => ({
    id,
    type,
    position: { x: 0, y: 0 },
    data: {},
});

const ids = () => {
    let n = 0;
    return () => `new-${n++}`;
};

const linear = (): Workflow => ({
    nodes: [
        node('trigger', 'trigger'),
        node('action', 'action'),
        node('delay', 'delay'),
    ],
    edges: [
        { id: 'e1', source: 'trigger', target: 'action', sourceHandle: null },
        { id: 'e2', source: 'action', target: 'delay', sourceHandle: null },
    ],
});

/** trigger → condition → yes: a1 → a2, no: a3 */
const branched = (): Workflow => ({
    nodes: [
        node('trigger', 'trigger'),
        node('condition', 'condition'),
        node('a1', 'action'),
        node('a2', 'delay'),
        node('a3', 'action'),
    ],
    edges: [
        { id: 'e1', source: 'trigger', target: 'condition' },
        { id: 'e2', source: 'condition', target: 'a1', sourceHandle: 'yes' },
        { id: 'e3', source: 'a1', target: 'a2' },
        { id: 'e4', source: 'condition', target: 'a3', sourceHandle: 'no' },
    ],
});

describe('insertNodeOnEdge', () => {
    it('sends the old next step to the yes branch of a new condition', () => {
        const result = insertNodeOnEdge(
            linear(),
            'e1',
            node('condition', 'condition'),
            ids(),
        )!;

        expect(result.edges).toContainEqual({
            id: 'new-1',
            source: 'condition',
            target: 'action',
            sourceHandle: 'yes',
        });
        // The no branch stays empty.
        expect(
            result.edges.filter(
                (e) => e.source === 'condition' && e.sourceHandle === 'no',
            ),
        ).toHaveLength(0);
    });

    it('keeps the handle of the old edge on the edge into the new step', () => {
        const result = insertNodeOnEdge(
            branched(),
            'e4',
            node('delay', 'delay'),
            ids(),
        )!;

        expect(result.edges).toContainEqual({
            id: 'new-0',
            source: 'condition',
            target: 'delay',
            sourceHandle: 'no',
        });
        expect(result.edges).toContainEqual({
            id: 'new-1',
            source: 'delay',
            target: 'a3',
            sourceHandle: null,
        });
        expect(result.edges.some((e) => e.id === 'e4')).toBe(false);
    });

    it('returns null for an edge that does not exist', () => {
        expect(
            insertNodeOnEdge(linear(), 'nope', node('x', 'delay'), ids()),
        ).toBeNull();
    });
});

describe('appendNode', () => {
    it('adds a step at a free handle and refuses a taken handle', () => {
        const free = appendNode(
            linear(),
            'delay',
            null,
            node('x', 'action'),
            ids(),
        );
        expect(free?.edges.at(-1)).toEqual({
            id: 'new-0',
            source: 'delay',
            target: 'x',
            sourceHandle: null,
        });

        expect(
            appendNode(linear(), 'action', null, node('y', 'action'), ids()),
        ).toBeNull();
    });
});

describe('removeNode', () => {
    it('connects the parent to the child of a removed action', () => {
        const result = removeNode(linear(), 'action', ids());

        expect(result.nodes.map((n) => n.id)).toEqual(['trigger', 'delay']);
        expect(result.edges).toEqual([
            {
                id: 'new-0',
                source: 'trigger',
                target: 'delay',
                sourceHandle: null,
            },
        ]);
    });

    it('removes a condition with all steps in its two branches', () => {
        const result = removeNode(branched(), 'condition', ids());

        expect(result.nodes.map((n) => n.id)).toEqual(['trigger']);
        expect(result.edges).toEqual([]);
    });

    it('never removes the trigger', () => {
        const workflow = linear();
        expect(removeNode(workflow, 'trigger', ids())).toBe(workflow);
    });
});

describe('deleteImpact and describeDelete', () => {
    it('counts the steps and the contacts under a condition', () => {
        const impact = deleteImpact(branched(), 'condition', {
            condition: 1,
            a2: 2,
            other: 9,
        });

        expect(impact).toEqual({
            type: 'condition',
            stepsBelow: 3,
            contacts: 3,
        });
        expect(describeDelete(impact!)).toEqual({
            title: 'Delete this condition?',
            description:
                'This also deletes the 3 steps under it, in the Yes and No branches. 3 contacts are at these steps now. The automation changes only when you save it.',
        });
    });

    it('describes the delete of one step with one contact', () => {
        const impact = deleteImpact(linear(), 'action', { action: 1 })!;

        expect(describeDelete(impact)).toEqual({
            title: 'Delete this step?',
            description:
                'The step before it connects to the step after it. 1 contact is at this step now. The automation changes only when you save it.',
        });
    });
});
