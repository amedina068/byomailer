<script setup lang="ts">
import { computed, inject } from 'vue';

import { builderKey } from '../builderContext';
import {
    ATTRIBUTE_OPERATOR_LABELS,
    type AttributeOperator,
    clampWhole,
    isEngagement,
    MAX_ENGAGEMENT_DAYS,
    MAX_PERCENT,
    MIN_PERCENT,
    operatorNeedsNumber,
    operatorNeedsValue,
} from '../conditionRules';

const props = defineProps<{
    nodeId: string;
    data: Record<string, unknown>;
}>();

const builder = inject(builderKey)!;

const type = computed(() => props.data.condition_type as string | undefined);
const operators = Object.keys(ATTRIBUTE_OPERATOR_LABELS) as AttributeOperator[];

const inputClass =
    'nodrag w-full min-w-0 rounded-md border border-border bg-background px-2 py-1.5 text-sm';
const numberClass =
    'nodrag w-20 rounded-md border border-border bg-background px-2 py-1.5 font-[family-name:var(--bm-font-mono)] text-sm tabular-nums';

const update = (updates: Record<string, unknown>) =>
    builder.updateNodeData(props.nodeId, updates);

// A number field accepts only whole numbers in its range. The field shows
// the corrected value, also when the stored value does not change.
const setWhole =
    (field: 'days' | 'percent', min: number, max: number) => (event: Event) => {
        const input = event.target as HTMLInputElement;
        const value = clampWhole(Number(input.value), min, max);
        input.value = String(value);
        update({ [field]: value });
    };

const setText = (field: string) => (event: Event) =>
    update({ [field]: (event.target as HTMLInputElement).value });

const setOperator = (event: Event) => {
    const operator = (event.target as HTMLSelectElement).value;
    update(
        operatorNeedsValue(operator)
            ? { operator }
            : { operator, attribute_value: undefined },
    );
};
</script>

<template>
    <div v-if="isEngagement(type)" class="mt-3 flex items-center gap-2 text-sm">
        <label
            :for="`condition-days-${nodeId}`"
            class="text-xs font-medium text-muted-foreground"
        >
            In the last
        </label>
        <input
            :id="`condition-days-${nodeId}`"
            type="number"
            inputmode="numeric"
            min="1"
            :max="MAX_ENGAGEMENT_DAYS"
            step="1"
            :class="numberClass"
            :disabled="!builder.isEditable"
            :value="data.days ?? ''"
            @change="setWhole('days', 1, MAX_ENGAGEMENT_DAYS)($event)"
        />
        <span class="text-xs text-muted-foreground">days</span>
    </div>

    <div v-else-if="type === 'attribute'" class="mt-3 grid min-w-0 gap-2">
        <label
            :for="`condition-attribute-${nodeId}`"
            class="text-xs font-medium text-muted-foreground"
        >
            Attribute
        </label>
        <input
            :id="`condition-attribute-${nodeId}`"
            type="text"
            maxlength="255"
            placeholder="plan"
            autocomplete="off"
            :list="`condition-attributes-${nodeId}`"
            :class="inputClass"
            :disabled="!builder.isEditable"
            :value="data.attribute_key ?? ''"
            @change="setText('attribute_key')($event)"
        />
        <datalist :id="`condition-attributes-${nodeId}`">
            <option
                v-for="name in builder.attributes ?? []"
                :key="name"
                :value="name"
            />
        </datalist>
        <select
            aria-label="Comparison"
            :class="inputClass"
            :disabled="!builder.isEditable"
            :value="data.operator ?? 'equals'"
            @change="setOperator"
        >
            <option v-for="op in operators" :key="op" :value="op">
                {{ ATTRIBUTE_OPERATOR_LABELS[op] }}
            </option>
        </select>
        <input
            v-if="operatorNeedsValue(data.operator ?? 'equals')"
            type="text"
            maxlength="1000"
            autocomplete="off"
            aria-label="Value"
            :inputmode="operatorNeedsNumber(data.operator) ? 'decimal' : 'text'"
            :placeholder="operatorNeedsNumber(data.operator) ? '10' : 'pro'"
            :class="inputClass"
            :disabled="!builder.isEditable"
            :value="data.attribute_value ?? ''"
            @change="setText('attribute_value')($event)"
        />
    </div>

    <div
        v-else-if="type === 'random_split'"
        class="mt-3 flex items-center gap-2 text-sm"
    >
        <label
            :for="`condition-percent-${nodeId}`"
            class="text-xs font-medium text-muted-foreground"
        >
            Send
        </label>
        <input
            :id="`condition-percent-${nodeId}`"
            type="number"
            inputmode="numeric"
            :min="MIN_PERCENT"
            :max="MAX_PERCENT"
            step="1"
            :class="numberClass"
            :disabled="!builder.isEditable"
            :value="data.percent ?? ''"
            @change="setWhole('percent', MIN_PERCENT, MAX_PERCENT)($event)"
        />
        <span class="text-xs text-muted-foreground">% to Yes</span>
    </div>
</template>
