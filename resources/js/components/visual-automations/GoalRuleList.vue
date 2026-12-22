<script setup lang="ts">
import { PhPlus, PhTrash } from '@phosphor-icons/vue';
import { computed } from 'vue';

import InputError from '@/components/InputError.vue';

import {
    GOAL_RULE_LABELS,
    GOAL_RULE_NAMES,
    GOAL_RULE_TYPES,
    type GoalRule,
    type GoalRuleKey,
    type GoalRuleType,
    goalOptionLabel,
    MAX_GOAL_RULES,
    newGoalRule,
} from './goalRules';
import { type Catalogs, optionsFor } from './workflowDefaults';

const props = defineProps<{
    ruleKey: GoalRuleKey;
    description: string;
    catalogs: Catalogs;
    errors: Record<string, string>;
}>();

const rules = defineModel<GoalRule[]>({ required: true });

const one = computed(() => GOAL_RULE_NAMES[props.ruleKey][0]);
const many = computed(() => GOAL_RULE_NAMES[props.ruleKey][1]);

const usableTypes = computed(() =>
    GOAL_RULE_TYPES.filter((t) => optionsFor(t, props.catalogs).length > 0),
);

// A stored rule keeps its type in the list, also when it has no records now.
const typesFor = (rule: GoalRule): GoalRuleType[] =>
    usableTypes.value.includes(rule.type)
        ? usableTypes.value
        : [rule.type, ...usableTypes.value];

const canAdd = computed(
    () => usableTypes.value.length > 0 && rules.value.length < MAX_GOAL_RULES,
);

const add = () => {
    rules.value = [...rules.value, newGoalRule(props.catalogs)];
};

const replace = (index: number, rule: GoalRule) => {
    rules.value = rules.value.map((current, i) =>
        i === index ? rule : current,
    );
};

const remove = (index: number) => {
    rules.value = rules.value.filter((_, i) => i !== index);
};

const selected = (event: Event): string =>
    (event.target as HTMLSelectElement).value;

const listError = computed(() => props.errors[`workflow.${props.ruleKey}`]);

const ruleError = (index: number): string | undefined => {
    const prefix = `workflow.${props.ruleKey}.${index}`;

    return Object.entries(props.errors).find(
        ([key]) => key === prefix || key.startsWith(`${prefix}.`),
    )?.[1];
};

const fieldClass =
    'min-w-0 flex-1 rounded-[var(--bm-radius)] border border-[var(--bm-border)] bg-[var(--bm-surface)] px-2 py-1.5 text-sm text-[var(--bm-text-1)] disabled:opacity-60';
</script>

<template>
    <div class="grid content-start gap-3" :data-test="`rules-${ruleKey}`">
        <div class="flex items-start justify-between gap-3">
            <div class="grid gap-0.5">
                <h3
                    class="text-sm font-medium text-[var(--bm-text-1)] first-letter:uppercase"
                >
                    {{ many }}
                </h3>
                <p class="text-xs text-[var(--bm-text-2)]">
                    {{ description }}
                </p>
            </div>
            <button
                type="button"
                :disabled="!canAdd"
                class="inline-flex shrink-0 items-center gap-1.5 rounded-[var(--bm-radius)] border border-[var(--bm-border)] px-2.5 py-1.5 text-xs font-medium text-[var(--bm-text-1)] transition-colors hover:border-[var(--bm-accent)] disabled:cursor-not-allowed disabled:opacity-50"
                @click="add"
            >
                <PhPlus :size="14" />
                Add {{ one }}
            </button>
        </div>

        <p
            v-if="!rules.length"
            class="rounded-[var(--bm-radius)] border border-dashed border-[var(--bm-border)] px-3 py-3 text-center text-xs text-[var(--bm-text-3)]"
        >
            No {{ many }}.
        </p>

        <div
            v-for="(rule, index) in rules"
            :key="index"
            data-test="rule"
            class="grid gap-1"
        >
            <div class="flex items-center gap-2">
                <select
                    data-test="rule-type"
                    :aria-label="`Type of ${one} ${index + 1}`"
                    :class="fieldClass"
                    :value="rule.type"
                    @change="
                        replace(
                            index,
                            newGoalRule(
                                catalogs,
                                selected($event) as GoalRuleType,
                            ),
                        )
                    "
                >
                    <option v-for="t in typesFor(rule)" :key="t" :value="t">
                        {{ GOAL_RULE_LABELS[t] }}
                    </option>
                </select>
                <select
                    data-test="rule-value"
                    :aria-label="`Record of ${one} ${index + 1}`"
                    :class="fieldClass"
                    :value="rule.value ?? ''"
                    @change="
                        replace(index, {
                            ...rule,
                            value: Number(selected($event)),
                        })
                    "
                >
                    <option v-if="rule.value == null" value="" disabled>
                        Select
                    </option>
                    <option
                        v-for="option in optionsFor(rule.type, catalogs)"
                        :key="option.id"
                        :value="option.id"
                    >
                        {{ goalOptionLabel(option) }}
                    </option>
                </select>
                <button
                    type="button"
                    data-test="remove-rule"
                    :aria-label="`Remove ${one} ${index + 1}`"
                    class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-[var(--bm-radius)] border border-[var(--bm-border)] text-[var(--bm-text-2)] transition-colors hover:border-[var(--bm-error)] hover:text-[var(--bm-error)] disabled:opacity-50"
                    @click="remove(index)"
                >
                    <PhTrash :size="16" />
                </button>
            </div>
            <InputError :message="ruleError(index)" />
        </div>

        <InputError :message="listError" />
    </div>
</template>
