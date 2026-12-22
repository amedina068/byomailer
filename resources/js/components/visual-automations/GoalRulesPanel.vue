<script setup lang="ts">
import { computed } from 'vue';

import GoalRuleList from './GoalRuleList.vue';
import { GOAL_RULE_TYPES, type GoalRule } from './goalRules';
import { type Catalogs, optionsFor } from './workflowDefaults';

const props = defineProps<{
    catalogs: Catalogs;
    errors: Record<string, string>;
    disabled?: boolean;
}>();

const goals = defineModel<GoalRule[]>('goals', { required: true });
const exitConditions = defineModel<GoalRule[]>('exitConditions', {
    required: true,
});

const hasRecords = computed(() =>
    GOAL_RULE_TYPES.some((t) => optionsFor(t, props.catalogs).length > 0),
);
</script>

<template>
    <fieldset
        class="grid gap-4 rounded-[var(--bm-radius-md)] border border-[var(--bm-border)] bg-[var(--bm-surface-2)] p-4 md:grid-cols-2"
        :disabled="props.disabled"
        aria-describedby="goal-rules-summary"
        data-test="goal-rules"
    >
        <legend
            class="px-1 text-[10px] font-semibold tracking-[1px] text-[var(--bm-text-3)] uppercase"
        >
            Goals and exit conditions
        </legend>

        <p
            id="goal-rules-summary"
            class="text-sm text-[var(--bm-text-2)] md:col-span-2"
        >
            The automation checks these rules before each step and every minute,
            also while a contact waits in a delay. A contact that meets one
            leaves the automation. If a contact meets a goal and an exit
            condition, the goal wins.
            <span v-if="!hasRecords" class="text-[var(--bm-text-3)]">
                Create a tag, list, topic or sequence first.
            </span>
        </p>

        <GoalRuleList
            v-model="goals"
            rule-key="goals"
            description="A contact that meets a goal leaves as converted."
            :catalogs="catalogs"
            :errors="errors"
        />

        <GoalRuleList
            v-model="exitConditions"
            rule-key="exit_conditions"
            description="A contact that meets an exit condition leaves."
            :catalogs="catalogs"
            :errors="errors"
        />
    </fieldset>
</template>
