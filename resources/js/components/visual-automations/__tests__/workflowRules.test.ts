import { describe, expect, it } from 'vitest';

import { buildDefaultWorkflow, createNode } from '../workflowDefaults';
import type { Workflow } from '../workflowGraph';
import {
    clampDelay,
    clientWorkflowErrors,
    mapWorkflowErrors,
    repairConditionHandles,
} from '../workflowRules';

const empty = { lists: [], tags: [], topics: [], sequences: [] };

const sent: Workflow = {
    nodes: [
        { id: 'trigger', type: 'trigger', position: { x: 0, y: 0 } },
        { id: 'cond', type: 'condition', position: { x: 0, y: 0 } },
        { id: 'delay', type: 'delay', position: { x: 0, y: 0 } },
    ],
    edges: [
        { id: 'e0', source: 'trigger', target: 'cond' },
        { id: 'e1', source: 'cond', target: 'delay', sourceHandle: null },
    ],
};

describe('mapWorkflowErrors', () => {
    it('puts node errors on node N of the payload, and edge errors on the right node', () => {
        const result = mapWorkflowErrors(
            {
                name: 'The name field is required.',
                workflow:
                    'This automation is live. Pause it before you change it.',
                'workflow.nodes.2.data.duration':
                    'The workflow.nodes.2.data.duration field must be an integer.',
                'workflow.edges.1.sourceHandle':
                    'Each path from a condition must start at its Yes or its No branch.',
                'workflow.edges.0.target':
                    'A step can have only one previous step. Two paths cannot join.',
            },
            sent,
        );

        expect(result.byNode).toEqual({
            delay: ['The duration field must be an integer.'],
            cond: [
                'Each path from a condition must start at its Yes or its No branch.',
                'A step can have only one previous step. Two paths cannot join.',
            ],
        });
        expect(result.general).toEqual([
            'This automation is live. Pause it before you change it.',
        ]);
        expect(result.firstNodeId).toBe('cond');
    });

    it('keeps an error for an unknown index in the summary', () => {
        const result = mapWorkflowErrors(
            { 'workflow.nodes.9.id': 'The id field is required.' },
            sent,
        );

        expect(result.byNode).toEqual({});
        expect(result.general).toEqual(['The id field is required.']);
        expect(result.firstNodeId).toBeNull();
    });
});

describe('clampDelay', () => {
    it('makes a whole number from 1 to the limit of the unit', () => {
        expect(clampDelay(1.5, 'days')).toBe(2);
        expect(clampDelay(1.4, 'days')).toBe(1);
        expect(clampDelay(0, 'hours')).toBe(1);
        expect(clampDelay(-4, 'minutes')).toBe(1);
        expect(clampDelay(99999, 'days')).toBe(365);
        expect(clampDelay(99999, 'hours')).toBe(8760);
        expect(clampDelay(9999999, 'minutes')).toBe(525600);
        expect(clampDelay(Number.NaN, 'days')).toBe(1);
    });
});

describe('clientWorkflowErrors', () => {
    it('asks for a target in each action and condition, but not for unsubscribe', () => {
        const workflow: Workflow = {
            nodes: [
                createNode('trigger', empty, 't'),
                createNode('action', empty, 'a'),
                createNode('condition', empty, 'c'),
                {
                    id: 'u',
                    type: 'action',
                    position: { x: 0, y: 0 },
                    data: { action_type: 'unsubscribe_contact', value: null },
                },
                {
                    id: 'd',
                    type: 'delay',
                    position: { x: 0, y: 0 },
                    data: { duration: 400, unit: 'days' },
                },
            ],
            edges: [],
        };

        expect(clientWorkflowErrors(workflow)).toEqual({
            'workflow.nodes.1.data.value': 'Select a target for this step.',
            'workflow.nodes.2.data.value': 'Select a target for this step.',
            'workflow.nodes.4.data.duration':
                'Enter a whole number from 1 to 365.',
        });
    });
});

describe('default workflow of an empty account', () => {
    it('never starts with an unsubscribe action', () => {
        const workflow = buildDefaultWorkflow(empty);
        const action = workflow.nodes.find((n) => n.type === 'action')!;

        expect(action.data).toEqual({ action_type: 'add_tag', value: null });
    });
});

describe('repairConditionHandles', () => {
    it('gives the free branch to a condition edge with no handle', () => {
        const result = repairConditionHandles(sent);

        expect(result.edges[1].sourceHandle).toBe('yes');
        expect(result.edges[0]).toBe(sent.edges[0]);
    });

    it('uses the no branch when the yes branch is taken', () => {
        const result = repairConditionHandles({
            nodes: sent.nodes,
            edges: [
                ...sent.edges,
                { id: 'e2', source: 'cond', target: 'x', sourceHandle: 'yes' },
            ],
        });

        expect(result.edges[1].sourceHandle).toBe('no');
    });
});
