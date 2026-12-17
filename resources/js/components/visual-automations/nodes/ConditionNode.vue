<script setup lang="ts">
import { PhGitBranch } from '@phosphor-icons/vue';
import type { NodeProps } from '@vue-flow/core';
import { Handle, Position } from '@vue-flow/core';
import { computed, inject } from 'vue';

import { builderKey } from '../builderContext';
import NodeCard from '../parts/NodeCard.vue';
import NodeTargetField from '../parts/NodeTargetField.vue';
import {
    CONDITION_LABELS,
    type ConditionBranchType,
    type SelectOption,
} from '../types';
import { firstValueFor } from '../workflowDefaults';

const props = defineProps<
    NodeProps<{
        condition_type?: ConditionBranchType;
        value?: number | null;
        contactCount?: number;
        errors?: string[];
    }>
>();

const builder = inject(builderKey)!;

const catalogs = () => ({
    lists: builder.lists,
    tags: builder.tags,
    topics: builder.topics ?? [],
    sequences: builder.sequences,
});

// All types show, also with no tag, list, topic or sequence. The target
// field then tells the user to make one.
const conditionTypes = Object.keys(CONDITION_LABELS) as ConditionBranchType[];

const conditionType = computed<ConditionBranchType>(
    () => props.data.condition_type ?? 'has_tag',
);

const optionLabel = (option: SelectOption): string => {
    const topicLike = option as SelectOption & { list_name?: string | null };
    return topicLike.list_name
        ? `${option.name} (${topicLike.list_name})`
        : option.name;
};

const setConditionType = (event: Event) => {
    const value = (event.target as HTMLSelectElement)
        .value as ConditionBranchType;
    builder.updateNodeData(props.id, {
        condition_type: value,
        value: firstValueFor(value, catalogs()),
    });
};

const setConditionValue = (value: number | null) =>
    builder.updateNodeData(props.id, { value });
</script>

<template>
    <NodeCard
        :node-id="id"
        title="Condition"
        :icon="PhGitBranch"
        accent="emerald"
        :count="data.contactCount"
        :errors="data.errors"
        deletable
    >
        <template #handles>
            <Handle
                type="target"
                :position="Position.Top"
                class="!h-3 !w-3 !border-2 !border-emerald-500 !bg-background"
            />
            <Handle
                id="yes"
                type="source"
                :position="Position.Bottom"
                :style="{ left: '25%' }"
                class="!h-3 !w-3 !border-2 !border-emerald-500 !bg-background"
            />
            <Handle
                id="no"
                type="source"
                :position="Position.Bottom"
                :style="{ left: '75%' }"
                class="!h-3 !w-3 !border-2 !border-red-400 !bg-background"
            />
        </template>

        <div class="mt-3 grid min-w-0 gap-2 text-sm">
            <label
                :for="`condition-type-${id}`"
                class="text-xs font-medium text-muted-foreground"
            >
                If contact
            </label>
            <select
                :id="`condition-type-${id}`"
                class="nodrag w-full min-w-0 truncate rounded-md border border-border bg-background px-2 py-1.5 text-sm"
                :disabled="!builder.isEditable"
                :value="conditionType"
                @change="setConditionType"
            >
                <option
                    v-for="type in conditionTypes"
                    :key="type"
                    :value="type"
                >
                    {{ CONDITION_LABELS[type] }}
                </option>
            </select>
        </div>

        <NodeTargetField
            :node-id="id"
            :type="conditionType"
            :value="data.value"
            :option-label="optionLabel"
            @change="setConditionValue"
        />

        <div class="mt-4 flex items-center justify-between text-xs font-medium">
            <span class="text-emerald-500">Yes</span>
            <span class="text-red-400">No</span>
        </div>
    </NodeCard>
</template>
