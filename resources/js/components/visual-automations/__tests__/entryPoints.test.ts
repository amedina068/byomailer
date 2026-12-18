import { describe, expect, it } from 'vitest';

import {
    calculatePlaceholders,
    GAP_X,
    layoutWorkflow,
    NODE_HEIGHT,
    NODE_WIDTH,
    type WorkflowEdge,
    type WorkflowNode,
} from '../layoutWorkflow';
import {
    addTrigger,
    deleteImpact,
    describeDelete,
    idsRemovedWith,
    removeNode,
    triggerCount,
    type Workflow,
} from '../workflowGraph';
import {
    clientWorkflowErrors,
    MAX_TRIGGERS,
    TRIGGER_COUNT_MESSAGE,
} from '../workflowRules';

const node = (id: string, type: string): WorkflowNode => ({
    id,
    type,
    position: { x: 0, y: 0 },
    data:
        type === 'trigger'
            ? { trigger_type: 'api' }
            : type === 'action'
              ? { action_type: 'unsubscribe_contact' }
              : {},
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

/** Two cards overlap when their boxes share any area. */
const cardsOverlap = (a: WorkflowNode, b: WorkflowNode): boolean =>
    Math.abs(a.position.x - b.position.x) < NODE_WIDTH &&
    Math.abs(a.position.y - b.position.y) < NODE_HEIGHT;

/** One trigger with one action, for each id. */
function triggers(...ids: string[]): Workflow {
    return {
        nodes: ids.flatMap((id) => [
            node(id, 'trigger'),
            node(`${id}-action`, 'action'),
        ]),
        edges: ids.map((id) => edge(id, `${id}-action`)),
    };
}

let n = 0;
const ids = () => `edge-${n++}`;

describe('layoutWorkflow with several entry points', () => {
    it('puts each trigger in its own column on the first row', () => {
        const { nodes, edges } = triggers('t1', 't2', 't3');

        const laid = layoutWorkflow(nodes, edges);

        expect(positionOf(laid, 't1').y).toBe(0);
        expect(positionOf(laid, 't2').y).toBe(0);
        expect(positionOf(laid, 't3').y).toBe(0);
        expect(positionOf(laid, 't2').x - positionOf(laid, 't1').x).toBe(
            NODE_WIDTH + GAP_X,
        );
        expect(positionOf(laid, 't3').x - positionOf(laid, 't2').x).toBe(
            NODE_WIDTH + GAP_X,
        );
    });

    it('keeps the path of each trigger under its trigger', () => {
        const { nodes, edges } = triggers('t1', 't2');

        const laid = layoutWorkflow(nodes, edges);

        expect(positionOf(laid, 't1-action').x).toBe(positionOf(laid, 't1').x);
        expect(positionOf(laid, 't2-action').x).toBe(positionOf(laid, 't2').x);
    });

    it('centers all columns on x = 0', () => {
        const { nodes, edges } = triggers('t1', 't2');

        const laid = layoutWorkflow(nodes, edges);
        const left = positionOf(laid, 't1').x;
        const right = positionOf(laid, 't2').x + NODE_WIDTH;

        expect(left + right).toBe(0);
    });

    it('gives a wide branch room, so the next column does not overlap it', () => {
        const workflow: Workflow = {
            nodes: [
                node('t1', 'trigger'),
                node('c1', 'condition'),
                node('yes', 'action'),
                node('no', 'action'),
                node('t2', 'trigger'),
                node('t2-action', 'action'),
            ],
            edges: [
                edge('t1', 'c1'),
                edge('c1', 'yes', 'yes'),
                edge('c1', 'no', 'no'),
                edge('t2', 't2-action'),
            ],
        };

        const laid = layoutWorkflow(workflow.nodes, workflow.edges);

        for (let i = 0; i < laid.length; i++) {
            for (let j = i + 1; j < laid.length; j++) {
                expect(
                    cardsOverlap(laid[i], laid[j]),
                    `${laid[i].id} overlaps ${laid[j].id}`,
                ).toBe(false);
            }
        }

        expect(positionOf(laid, 't2').x).toBeGreaterThanOrEqual(
            positionOf(laid, 'no').x + NODE_WIDTH + GAP_X,
        );
    });

    it('does not put the add button of a new trigger on another column', () => {
        const workflow = addTrigger(triggers('t1'), node('t2', 'trigger'))!;

        const laid = layoutWorkflow(workflow.nodes, workflow.edges);
        const add = calculatePlaceholders(laid, workflow.edges).find(
            (p) => p.sourceId === 't2' && !p.insertOnEdgeId,
        )!;

        expect(add.position.x).toBe(positionOf(laid, 't2').x);
        expect(Math.abs(add.position.x - positionOf(laid, 't1-action').x)).toBe(
            NODE_WIDTH + GAP_X,
        );
    });
});

describe('entry point edits', () => {
    it('adds a trigger with no next step', () => {
        const next = addTrigger(triggers('t1'), node('t2', 'trigger'))!;

        expect(triggerCount(next)).toBe(2);
        expect(next.edges).toHaveLength(1);
    });

    it(`adds at most ${MAX_TRIGGERS} triggers`, () => {
        const full = triggers('t1', 't2', 't3', 't4', 't5');

        expect(addTrigger(full, node('t6', 'trigger'))).toBeNull();
    });

    it('does not delete the only trigger', () => {
        expect(idsRemovedWith(triggers('t1'), 't1')).toEqual([]);
    });

    it('deletes a second trigger with its whole path', () => {
        const workflow = triggers('t1', 't2');

        const next = removeNode(workflow, 't2', ids);

        expect(next.nodes.map((n) => n.id)).toEqual(['t1', 't1-action']);
        expect(next.edges.map((e) => e.id)).toEqual(['t1-t1-action']);
    });

    it('describes the delete of an entry point', () => {
        const impact = deleteImpact(triggers('t1', 't2'), 't2', {
            't2-action': 3,
        })!;

        const text = describeDelete(impact);

        expect(text.title).toBe('Delete this entry point?');
        expect(text.description).toContain('1 step after it');
        expect(text.description).toContain('3 contacts are at these steps');
    });
});

describe('the trigger count rule of the browser', () => {
    it.each([
        [0, true],
        [1, false],
        [5, false],
        [6, true],
    ])('%i triggers gives an error: %s', (count, hasError) => {
        const workflow = triggers(
            ...Array.from({ length: count }, (_, i) => `t${i}`),
        );

        const errors = clientWorkflowErrors(workflow);

        expect(errors['workflow.nodes'] === TRIGGER_COUNT_MESSAGE).toBe(
            hasError,
        );
    });
});
