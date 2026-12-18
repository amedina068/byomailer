import { describe, expect, it } from 'vitest';

import {
    branchLabel,
    clampWhole,
    conditionFieldDefaults,
    conditionFieldErrors,
} from '../conditionRules';
import { calculatePlaceholders } from '../layoutWorkflow';
import { optionsFor, targetKind } from '../workflowDefaults';
import type { Workflow } from '../workflowGraph';
import { clientWorkflowErrors, needsValue } from '../workflowRules';

const condition = (data: Record<string, unknown>): Workflow => ({
    nodes: [
        { id: 'trigger', type: 'trigger', position: { x: 0, y: 0 } },
        {
            id: 'cond',
            type: 'condition',
            position: { x: 0, y: 0 },
            data,
        },
    ],
    edges: [{ id: 'e0', source: 'trigger', target: 'cond' }],
});

describe('needsValue', () => {
    it('needs a target for membership and segment conditions only', () => {
        for (const type of [
            'has_tag',
            'in_list',
            'in_sequence',
            'in_segment',
            'not_in_segment',
        ]) {
            expect(needsValue('condition', { condition_type: type })).toBe(
                true,
            );
        }

        for (const type of [
            'opened_email',
            'clicked_email',
            'attribute',
            'random_split',
        ]) {
            expect(needsValue('condition', { condition_type: type })).toBe(
                false,
            );
        }
    });

    it('needs a target for a condition with no type', () => {
        expect(needsValue('condition', {})).toBe(true);
    });
});

describe('conditionFieldErrors', () => {
    it.each([
        [0, true],
        [1, false],
        [365, false],
        [366, true],
        [1.5, true],
        [undefined, true],
    ])('checks the engagement window %s', (days, hasError) => {
        const errors = conditionFieldErrors({
            condition_type: 'clicked_email',
            days,
        });

        expect('days' in errors).toBe(hasError);
    });

    it.each([
        [0, true],
        [1, false],
        [99, false],
        [100, true],
        [null, true],
    ])('checks the split percent %s', (percent, hasError) => {
        const errors = conditionFieldErrors({
            condition_type: 'random_split',
            percent,
        });

        expect('percent' in errors).toBe(hasError);
    });

    it('accepts a valid attribute condition for each operator', () => {
        const values: Record<string, string | undefined> = {
            equals: 'pro',
            not_equals: 'pro',
            contains: 'pr',
            is_set: undefined,
            is_not_set: undefined,
            greater_than: '10',
            less_than: '-2.5',
        };

        for (const [operator, value] of Object.entries(values)) {
            expect(
                conditionFieldErrors({
                    condition_type: 'attribute',
                    attribute_key: 'plan name',
                    operator,
                    attribute_value: value,
                }),
            ).toEqual({});
        }
    });

    it.each([
        [{ operator: 'equals', attribute_value: 'x' }, 'attribute_key'],
        [
            { attribute_key: '  ', operator: 'equals', attribute_value: 'x' },
            'attribute_key',
        ],
        [
            {
                attribute_key: 'plan<script>',
                operator: 'equals',
                attribute_value: 'x',
            },
            'attribute_key',
        ],
        [{ attribute_key: 'plan', attribute_value: 'x' }, 'operator'],
        [
            { attribute_key: 'plan', operator: 'near', attribute_value: 'x' },
            'operator',
        ],
        [{ attribute_key: 'plan', operator: 'equals' }, 'attribute_value'],
        [
            {
                attribute_key: 'plan',
                operator: 'contains',
                attribute_value: ' ',
            },
            'attribute_value',
        ],
        [
            {
                attribute_key: 'plan',
                operator: 'greater_than',
                attribute_value: 'ten',
            },
            'attribute_value',
        ],
    ])('rejects the attribute condition %o', (fields, field) => {
        const errors = conditionFieldErrors({
            condition_type: 'attribute',
            ...fields,
        });

        expect(errors).toHaveProperty(field);
    });

    it('puts the errors on the node keys of the server', () => {
        const errors = clientWorkflowErrors(
            condition({ condition_type: 'random_split', percent: 0 }),
        );

        expect(errors).toEqual({
            'workflow.nodes.1.data.percent':
                'Enter a whole percent from 1 to 99.',
        });
    });

    it('asks for a segment when a segment condition has none', () => {
        const errors = clientWorkflowErrors(
            condition({ condition_type: 'in_segment', value: null }),
        );

        expect(errors).toHaveProperty('workflow.nodes.1.data.value');
    });

    it('accepts an engagement condition with no sequence', () => {
        expect(
            clientWorkflowErrors(
                condition({
                    condition_type: 'opened_email',
                    days: 30,
                    value: null,
                }),
            ),
        ).toEqual({});
    });
});

describe('conditionFieldDefaults', () => {
    it('gives each type its own fields and clears the others', () => {
        expect(conditionFieldDefaults('opened_email')).toMatchObject({
            days: 30,
            percent: undefined,
            attribute_key: undefined,
        });
        expect(conditionFieldDefaults('random_split')).toMatchObject({
            percent: 50,
            days: undefined,
        });
        expect(conditionFieldDefaults('attribute')).toMatchObject({
            attribute_key: '',
            operator: 'equals',
            attribute_value: '',
            days: undefined,
        });
        expect(
            Object.values(conditionFieldDefaults('has_tag')).every(
                (value) => value === undefined,
            ),
        ).toBe(true);
    });
});

describe('clampWhole', () => {
    it('rounds and limits the number', () => {
        expect(clampWhole(0, 1, 99)).toBe(1);
        expect(clampWhole(150, 1, 99)).toBe(99);
        expect(clampWhole(33.6, 1, 99)).toBe(34);
        expect(clampWhole(Number.NaN, 1, 365)).toBe(1);
    });
});

describe('branchLabel', () => {
    it('shows the share of each branch of a random split', () => {
        const data = { condition_type: 'random_split', percent: 30 };

        expect(branchLabel(data, 'yes')).toBe('Yes (30%)');
        expect(branchLabel(data, 'no')).toBe('No (70%)');
    });

    it('shows plain labels for other conditions and a bad percent', () => {
        expect(branchLabel({ condition_type: 'has_tag' }, 'yes')).toBe('Yes');
        expect(
            branchLabel({ condition_type: 'random_split', percent: 0 }, 'no'),
        ).toBe('No');
    });

    it('labels the add step buttons of a split', () => {
        const workflow = condition({
            condition_type: 'random_split',
            percent: 1,
        });
        const labels = calculatePlaceholders(workflow.nodes, workflow.edges)
            .filter((p) => p.sourceId === 'cond' && !p.insertOnEdgeId)
            .map((p) => p.label);

        expect(labels).toEqual(['Yes (1%)', 'No (99%)']);
    });
});

describe('targets', () => {
    const catalogs = {
        lists: [],
        tags: [],
        topics: [],
        sequences: [{ id: 3, name: 'Welcome' }],
        segments: [{ id: 7, name: 'Buyers' }],
    };

    it('reads segments for segment conditions and sequences for engagement', () => {
        expect(targetKind('in_segment')).toBe('segment');
        expect(optionsFor('not_in_segment', catalogs)).toEqual(
            catalogs.segments,
        );
        expect(targetKind('opened_email')).toBe('sequence');
        expect(targetKind('random_split')).toBeNull();
        expect(targetKind('attribute')).toBeNull();
    });

    it('gives no options when the page has no segments', () => {
        expect(
            optionsFor('in_segment', { ...catalogs, segments: undefined }),
        ).toEqual([]);
    });
});
