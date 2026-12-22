/**
 * The goals and the exit conditions of an automation. The workflow keeps
 * them in `goals` and `exit_conditions`. The rules copy
 * VisualAutomationGoalRules on the server for a browser check.
 */
import { reactive } from 'vue';

import type { SelectOption } from './types';
import { type Catalogs, optionsFor } from './workflowDefaults';

export const GOAL_RULE_TYPES = [
    'has_tag',
    'in_list',
    'subscribed_to_topic',
    'in_sequence',
] as const;

export type GoalRuleType = (typeof GOAL_RULE_TYPES)[number];

export type GoalRuleKey = 'goals' | 'exit_conditions';

export interface GoalRule {
    type: GoalRuleType;
    value: number | null;
}

/** The rule fields of a stored workflow. Old workflows have none. */
export type GoalRuleFields = Partial<Record<GoalRuleKey, GoalRule[] | null>>;

/** The server limit in VisualAutomationGoalRules::MAX_RULES. */
export const MAX_GOAL_RULES = 10;

export const GOAL_RULE_LABELS: Record<GoalRuleType, string> = {
    has_tag: 'Has tag',
    in_list: 'In list',
    subscribed_to_topic: 'Subscribed to topic',
    in_sequence: 'In sequence',
};

export const GOAL_RULE_NAMES: Record<GoalRuleKey, [string, string]> = {
    goals: ['goal', 'goals'],
    exit_conditions: ['exit condition', 'exit conditions'],
};

export interface GoalRuleState {
    goals: GoalRule[];
    exit_conditions: GoalRule[];
    /** The errors of the browser check or of the server, by field key. */
    errors: Record<string, string>;
}

const copy = (rules: GoalRule[] | null | undefined): GoalRule[] =>
    (rules ?? []).map((rule) => ({ type: rule.type, value: rule.value }));

/** The rule fields that the page sends in the workflow. */
export const goalRuleData = (
    state: GoalRuleState,
): Record<GoalRuleKey, GoalRule[]> => ({
    goals: state.goals,
    exit_conditions: state.exit_conditions,
});

/** A new rule of the type, or of the first type that has a record. */
export function newGoalRule(catalogs: Catalogs, type?: GoalRuleType): GoalRule {
    const ruleType =
        type ??
        GOAL_RULE_TYPES.find((t) => optionsFor(t, catalogs).length) ??
        GOAL_RULE_TYPES[0];

    return {
        type: ruleType,
        value: optionsFor(ruleType, catalogs)[0]?.id ?? null,
    };
}

/** The label of a record. A topic also names its list. */
export const goalOptionLabel = (option: SelectOption): string => {
    const topic = option as SelectOption & { list_name?: string | null };

    return topic.list_name
        ? `${option.name} (${topic.list_name})`
        : option.name;
};

/** The errors that the browser can find before it sends the rules. */
export function goalRuleBrowserErrors(
    state: GoalRuleState,
): Record<string, string> {
    const errors: Record<string, string> = {};

    for (const key of ['goals', 'exit_conditions'] as const) {
        const [one, many] = GOAL_RULE_NAMES[key];

        state[key].forEach((rule, index) => {
            if (rule.value == null) {
                errors[`workflow.${key}.${index}.value`] =
                    `Select a tag, list, topic or sequence for each ${one}.`;
            }
        });

        if (state[key].length > MAX_GOAL_RULES) {
            errors[`workflow.${key}`] =
                `An automation can have at most ${MAX_GOAL_RULES} ${many}.`;
        }
    }

    return errors;
}

const RULE_KEY = /^workflow\.(goals|exit_conditions)(\.|$)/;

/** Whether an error key belongs to the goals or the exit conditions. */
export const isGoalRuleKey = (key: string): boolean => RULE_KEY.test(key);

/** The errors of the goals and the exit conditions, from all errors. */
export function goalRuleErrorsOf(
    errors: Record<string, string | undefined>,
): Record<string, string> {
    return Object.fromEntries(
        Object.entries(errors).filter(
            (entry): entry is [string, string] =>
                !!entry[1] && isGoalRuleKey(entry[0]),
        ),
    );
}

/**
 * The rules of the builder, read from the stored workflow. The page sends
 * `data()` in the workflow and gives all errors to `showErrors()`.
 */
export function useGoalRules(workflow: object | undefined) {
    const stored = workflow as GoalRuleFields | undefined;
    const state = reactive<GoalRuleState>({
        goals: copy(stored?.goals),
        exit_conditions: copy(stored?.exit_conditions),
        errors: {},
    });

    return {
        state,
        data: () => goalRuleData(state),
        browserErrors: () => goalRuleBrowserErrors(state),
        showErrors: (errors: Record<string, string | undefined>) => {
            state.errors = goalRuleErrorsOf(errors);
        },
    };
}
