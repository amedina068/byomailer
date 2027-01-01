import { describe, expect, it } from 'vitest';

import {
    GOAL_RULE_TYPES,
    goalRuleBrowserErrors,
    goalRuleData,
    goalRuleErrorsOf,
    isGoalRuleKey,
    MAX_GOAL_RULES,
    newGoalRule,
    useGoalRules,
} from '../goalRules';
import type { Catalogs } from '../workflowDefaults';
import { mapWorkflowErrors } from '../workflowRules';

const catalogs: Catalogs = {
    tags: [],
    lists: [{ id: 7, name: 'Newsletter' }],
    topics: [],
    sequences: [{ id: 9, name: 'Onboarding' }],
};

describe('goalRules', () => {
    it('copies the server rule types', () => {
        expect(GOAL_RULE_TYPES).toEqual([
            'has_tag',
            'in_list',
            'subscribed_to_topic',
            'in_sequence',
        ]);
        expect(MAX_GOAL_RULES).toBe(10);
    });

    it('starts a new rule at the first type that has a record', () => {
        expect(newGoalRule(catalogs)).toEqual({ type: 'in_list', value: 7 });
        expect(newGoalRule(catalogs, 'in_sequence')).toEqual({
            type: 'in_sequence',
            value: 9,
        });
    });

    it('starts with no value when the account has no record', () => {
        expect(
            newGoalRule({ tags: [], lists: [], topics: [], sequences: [] }),
        ).toEqual({ type: 'has_tag', value: null });
    });

    it('reads the stored rules and copies them', () => {
        const stored = [{ type: 'has_tag' as const, value: 3 }];
        const rules = useGoalRules({ goals: stored, exit_conditions: null });

        rules.state.goals[0].value = 4;

        expect(stored[0].value).toBe(3);
        expect(rules.data()).toEqual({
            goals: [{ type: 'has_tag', value: 4 }],
            exit_conditions: [],
        });
        expect(goalRuleData(useGoalRules(undefined).state)).toEqual({
            goals: [],
            exit_conditions: [],
        });
    });

    it('finds a rule with no value and a list that is too long', () => {
        const { state } = useGoalRules({
            goals: [
                { type: 'has_tag', value: 1 },
                { type: 'in_list', value: null },
            ],
            exit_conditions: Array.from({ length: 11 }, () => ({
                type: 'has_tag' as const,
                value: 1,
            })),
        });

        expect(goalRuleBrowserErrors(state)).toEqual({
            'workflow.goals.1.value':
                'Select a tag, list, topic or sequence for each goal.',
            'workflow.exit_conditions':
                'An automation can have at most 10 exit conditions.',
        });
    });

    it('shows only the errors of the rules', () => {
        const rules = useGoalRules({
            goals: [{ type: 'has_tag', value: null }],
        });

        rules.showErrors({
            ...rules.browserErrors(),
            'workflow.nodes.0.data.value': 'A node error.',
        });

        expect(rules.state.errors).toEqual({
            'workflow.goals.0.value':
                'Select a tag, list, topic or sequence for each goal.',
        });
    });

    it('keeps only the errors of the rules', () => {
        expect(isGoalRuleKey('workflow.goals')).toBe(true);
        expect(isGoalRuleKey('workflow.exit_conditions.0.type')).toBe(true);
        expect(isGoalRuleKey('workflow.goalsX')).toBe(false);
        expect(isGoalRuleKey('workflow.nodes.0.data.value')).toBe(false);

        expect(
            goalRuleErrorsOf({
                'workflow.nodes': 'A node error.',
                'workflow.goals.0.value': 'A goal error.',
                'workflow.exit_conditions': undefined,
            }),
        ).toEqual({ 'workflow.goals.0.value': 'A goal error.' });
    });

    it('keeps the rule errors off the canvas', () => {
        const mapped = mapWorkflowErrors(
            {
                'workflow.goals.0.value': 'A goal error.',
                'workflow.exit_conditions': 'An exit condition error.',
            },
            { nodes: [], edges: [] },
        );

        expect(mapped.general).toEqual([]);
    });
});
