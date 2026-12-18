<script setup lang="ts">
import { PhClock } from '@phosphor-icons/vue';
import type { NodeProps } from '@vue-flow/core';
import { Handle, Position } from '@vue-flow/core';
import { computed, inject } from 'vue';

import { builderKey } from '../builderContext';
import NodeCard from '../parts/NodeCard.vue';
import { clampDelay, delayLimit } from '../workflowRules';

const props = defineProps<
    NodeProps<{
        duration?: number;
        unit?: string;
        contactCount?: number;
        errors?: string[];
    }>
>();

const builder = inject(builderKey)!;

const duration = computed(() => props.data.duration ?? 1);
const unit = computed(() => props.data.unit ?? 'days');
const max = computed(() => delayLimit(unit.value));

// The input accepts only whole numbers from 1 to the limit of the unit.
// The field shows the corrected value, also when the stored value does
// not change (for example 1.4 becomes 1).
const setDuration = (event: Event) => {
    const input = event.target as HTMLInputElement;
    const value = clampDelay(Number(input.value), unit.value);
    input.value = String(value);
    builder.updateNodeData(props.id, { duration: value });
};

const setUnit = (event: Event) => {
    const value = (event.target as HTMLSelectElement).value;
    builder.updateNodeData(props.id, {
        unit: value,
        duration: clampDelay(duration.value, value),
    });
};
</script>

<template>
    <NodeCard
        :node-id="id"
        title="Delay"
        :icon="PhClock"
        accent="purple"
        :count="data.contactCount"
        :errors="data.errors"
        deletable
    >
        <template #handles>
            <Handle
                type="target"
                :position="Position.Top"
                class="!h-3 !w-3 !border-2 !border-purple-500 !bg-background"
            />
            <Handle
                type="source"
                :position="Position.Bottom"
                class="!h-3 !w-3 !border-2 !border-purple-500 !bg-background"
            />
        </template>

        <div class="mt-3 flex items-center gap-2">
            <label
                :for="`delay-duration-${id}`"
                class="text-xs font-medium text-muted-foreground"
            >
                Wait
            </label>
            <input
                :id="`delay-duration-${id}`"
                type="number"
                inputmode="numeric"
                min="1"
                step="1"
                :max="max"
                :disabled="!builder.isEditable"
                :aria-describedby="`delay-limit-${id}`"
                class="nodrag w-24 rounded-md border border-border bg-background px-2 py-1.5 font-[family-name:var(--bm-font-mono)] text-sm tabular-nums"
                :value="duration"
                @change="setDuration"
            />
            <select
                aria-label="Delay unit"
                :disabled="!builder.isEditable"
                class="nodrag min-w-0 flex-1 rounded-md border border-border bg-background px-2 py-1.5 text-sm"
                :value="unit"
                @change="setUnit"
            >
                <option value="minutes">Minutes</option>
                <option value="hours">Hours</option>
                <option value="days">Days</option>
            </select>
        </div>
        <p :id="`delay-limit-${id}`" class="mt-2 text-xs text-muted-foreground">
            A whole number from 1 to
            <span class="font-[family-name:var(--bm-font-mono)] tabular-nums">{{
                max
            }}</span>.
        </p>
    </NodeCard>
</template>
