import { describe, expect, it } from 'vitest';

import {
    calculatePlaceholders,
    GAP_X,
    layoutWorkflow,
    NODE_HEIGHT,
    NODE_WIDTH,
    type PlaceholderEndpoint,
    type WorkflowEdge,
    type WorkflowNode,
} from '../layoutWorkflow';
import { insertNodeOnEdge } from '../workflowGraph';

const node = (id: string, type: string): WorkflowNode => ({
    id,
    type,
    position: { x: 0, y: 0 },
    data: type === 'trigger' ? { trigger_type: 'tag_added' } : {},
});

const edge = (
    source: string,
    target: string,
    sourceHandle: string | null = null,
): WorkflowEdge => ({
    id: `${source}-${target}`,
    source,
    target,
    sourceHandle,
});

const positionOf = (nodes: WorkflowNode[], id: string) =>
    nodes.find((n) => n.id === id)!.position;

const ROW = NODE_HEIGHT + 80;

/** Each pair of placeholders must not overlap. A button is 36px wide. */
const overlaps = (a: PlaceholderEndpoint, b: PlaceholderEndpoint): boolean =>
    Math.abs(a.position.x - b.position.x) < 36 &&
    Math.abs(a.position.y - b.position.y) < 36;

/** A tree of conditions, `depth` levels deep, under the trigger. */
function bigGraph(depth: number): {
    nodes: WorkflowNode[];
    edges: WorkflowEdge[];
} {
    const nodes = [node('trigger', 'trigger')];
    const edges: WorkflowEdge[] = [];
    let parents: Array<{ id: string; handle: string | null }> = [
        { id: 'trigger', handle: null },
    ];

    for (let d = 0; d < depth; d++) {
        const next: Array<{ id: string; handle: string | null }> = [];

        parents.forEach((parent, i) => {
            const id = `c${d}-${i}`;
            nodes.push(node(id, 'condition'));
            edges.push(edge(parent.id, id, parent.handle));
            next.push({ id, handle: 'yes' }, { id, handle: 'no' });
        });

        parents = next;
    }

    return { nodes, edges };
}

describe('layoutWorkflow', () => {
    it('puts a linear flow in one column, one row for each step', () => {
        const nodes = [
            node('trigger', 'trigger'),
            node('action', 'action'),
            node('delay', 'delay'),
        ];
        const edges = [edge('trigger', 'action'), edge('action', 'delay')];

        const laid = layoutWorkflow(nodes, edges);

        expect(positionOf(laid, 'trigger')).toEqual({
            x: -NODE_WIDTH / 2,
            y: 0,
        });
        expect(positionOf(laid, 'action')).toEqual({
            x: -NODE_WIDTH / 2,
            y: ROW,
        });
        expect(positionOf(laid, 'delay')).toEqual({
            x: -NODE_WIDTH / 2,
            y: 2 * ROW,
        });
    });

    it('puts the yes branch on the left and the no branch on the right', () => {
        const nodes = [
            node('trigger', 'trigger'),
            node('condition', 'condition'),
            node('yes', 'action'),
            node('no', 'action'),
        ];
        const edges = [
            edge('trigger', 'condition'),
            edge('condition', 'no', 'no'),
            edge('condition', 'yes', 'yes'),
        ];

        const laid = layoutWorkflow(nodes, edges);
        const yes = positionOf(laid, 'yes');
        const no = positionOf(laid, 'no');

        expect(yes.y).toBe(2 * ROW);
        expect(no.y).toBe(2 * ROW);
        expect(no.x - yes.x).toBe(NODE_WIDTH + GAP_X);
    });

    it('lays out the old next step under a condition that was inserted on an edge', () => {
        const start = {
            nodes: [node('trigger', 'trigger'), node('action', 'action')],
            edges: [{ id: 'e1', source: 'trigger', target: 'action' }],
        };
        let n = 0;
        const inserted = insertNodeOnEdge(
            start,
            'e1',
            node('condition', 'condition'),
            () => `e-new-${n++}`,
        )!;

        const laid = layoutWorkflow(inserted.nodes, inserted.edges);

        // Before the fix, the action had no branch and kept the trigger position.
        expect(positionOf(laid, 'condition').y).toBe(ROW);
        expect(positionOf(laid, 'action').y).toBe(2 * ROW);
        expect(positionOf(laid, 'action')).not.toEqual(
            positionOf(laid, 'trigger'),
        );

        const placeholders = calculatePlaceholders(laid, inserted.edges);
        const noBranch = placeholders.find(
            (p) => p.sourceId === 'condition' && !p.insertOnEdgeId,
        );
        expect(noBranch?.sourceHandle).toBe('no');
        expect(noBranch?.label).toBe('No');
    });

    it('gives each edge of a big graph its own insert button, with no overlap', () => {
        const { nodes, edges } = bigGraph(4);
        expect(nodes.length).toBeGreaterThanOrEqual(16);

        const laid = layoutWorkflow(nodes, edges);
        const placeholders = calculatePlaceholders(laid, edges);
        const inserts = placeholders.filter((p) => p.insertOnEdgeId);

        expect(inserts).toHaveLength(edges.length);

        for (let i = 0; i < placeholders.length; i++) {
            for (let j = i + 1; j < placeholders.length; j++) {
                expect(
                    overlaps(placeholders[i], placeholders[j]),
                    `${placeholders[i].id} overlaps ${placeholders[j].id}`,
                ).toBe(false);
            }
        }
    });

    it('puts each insert button in the gap right above its target', () => {
        const nodes = [node('trigger', 'trigger'), node('action', 'action')];
        const edges = [edge('trigger', 'action')];

        const laid = layoutWorkflow(nodes, edges);
        const insert = calculatePlaceholders(laid, edges).find(
            (p) => p.insertOnEdgeId,
        )!;
        const target = positionOf(laid, 'action');

        expect(insert.position.x).toBe(target.x);
        expect(insert.position.y).toBeLessThan(target.y);
        expect(insert.position.y).toBeGreaterThan(NODE_HEIGHT);
    });
});
