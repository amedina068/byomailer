import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

import type { GoalRule } from '../goalRules';
import GoalRulesPanel from '../GoalRulesPanel.vue';
import type { Catalogs } from '../workflowDefaults';

const catalogs: Catalogs = {
    tags: [
        { id: 1, name: 'Customer' },
        { id: 2, name: 'Lead' },
    ],
    lists: [{ id: 7, name: 'Newsletter' }],
    topics: [],
    sequences: [{ id: 9, name: 'Onboarding' }],
};

const mountPanel = (
    goals: GoalRule[],
    exitConditions: GoalRule[] = [],
    extra: Record<string, unknown> = {},
) => {
    const wrapper = mount(GoalRulesPanel, {
        props: {
            goals,
            exitConditions,
            catalogs,
            errors: {},
            'onUpdate:goals': (value: GoalRule[]) =>
                wrapper.setProps({ goals: value }),
            'onUpdate:exitConditions': (value: GoalRule[]) =>
                wrapper.setProps({ exitConditions: value }),
            ...extra,
        },
    });

    return wrapper;
};

const lastGoals = (wrapper: ReturnType<typeof mountPanel>): GoalRule[] =>
    wrapper.emitted('update:goals')!.at(-1)![0] as GoalRule[];

const list = (wrapper: ReturnType<typeof mountPanel>, key: string) =>
    wrapper.get(`[data-test="rules-${key}"]`);

describe('GoalRulesPanel', () => {
    it('shows the empty text of each list', () => {
        const wrapper = mountPanel([]);

        expect(list(wrapper, 'goals').text()).toContain('No goals.');
        expect(list(wrapper, 'exit_conditions').text()).toContain(
            'No exit conditions.',
        );
    });

    it('adds a goal with the first type and its first record', async () => {
        const wrapper = mountPanel([]);

        await list(wrapper, 'goals').get('button').trigger('click');

        expect(lastGoals(wrapper)).toEqual([{ type: 'has_tag', value: 1 }]);
        expect(wrapper.findAll('[data-test="rule"]')).toHaveLength(1);
    });

    it('offers only the types that have records', () => {
        const wrapper = mountPanel([{ type: 'has_tag', value: 1 }]);

        const types = wrapper
            .findAll('[data-test="rule-type"] option')
            .map((option) => option.text());

        expect(types).toEqual(['Has tag', 'In list', 'In sequence']);
    });

    it('selects the first record of a new type', async () => {
        const wrapper = mountPanel([{ type: 'has_tag', value: 2 }]);

        await wrapper.get('[data-test="rule-type"]').setValue('in_sequence');

        expect(lastGoals(wrapper)).toEqual([{ type: 'in_sequence', value: 9 }]);
    });

    it('changes the record and removes a rule', async () => {
        const wrapper = mountPanel([
            { type: 'has_tag', value: 1 },
            { type: 'in_list', value: 7 },
        ]);

        await wrapper.get('[data-test="rule-value"]').setValue('2');
        expect(lastGoals(wrapper)[0]).toEqual({ type: 'has_tag', value: 2 });

        await wrapper.findAll('[data-test="remove-rule"]')[1].trigger('click');
        expect(lastGoals(wrapper)).toEqual([{ type: 'has_tag', value: 2 }]);
    });

    it('locks the rules of a live automation', () => {
        const wrapper = mountPanel([{ type: 'has_tag', value: 1 }], [], {
            disabled: true,
        });

        expect(wrapper.get('fieldset').attributes('disabled')).toBeDefined();
    });

    it('stops at ten rules', () => {
        const wrapper = mountPanel(
            Array.from({ length: 10 }, () => ({
                type: 'has_tag' as const,
                value: 1,
            })),
        );

        expect(
            list(wrapper, 'goals').get('button').attributes('disabled'),
        ).toBeDefined();
    });

    it('shows each error under its list and its rule', () => {
        const wrapper = mountPanel([], [{ type: 'in_list', value: null }], {
            errors: {
                'workflow.goals':
                    'One or more goals use a tag that is deleted or does not belong to your account.',
                'workflow.exit_conditions.0.value':
                    'Select a tag, list, topic or sequence for each exit condition.',
            },
        });

        expect(list(wrapper, 'goals').text()).toContain(
            'One or more goals use a tag',
        );
        expect(list(wrapper, 'goals').text()).not.toContain('each exit');
        expect(list(wrapper, 'exit_conditions').text()).toContain(
            'Select a tag, list, topic or sequence for each exit condition.',
        );
    });

    it('asks for a record when the account has none', () => {
        const wrapper = mountPanel([], [], {
            catalogs: { tags: [], lists: [], topics: [], sequences: [] },
        });

        expect(wrapper.text()).toContain(
            'Create a tag, list, topic or sequence first.',
        );
        expect(
            list(wrapper, 'goals').get('button').attributes('disabled'),
        ).toBeDefined();
    });
});
