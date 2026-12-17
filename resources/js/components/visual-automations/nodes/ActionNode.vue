<script setup lang="ts">
import { PhPlay } from '@phosphor-icons/vue';
import type { NodeProps } from '@vue-flow/core';
import { Handle, Position } from '@vue-flow/core';
import { computed, inject } from 'vue';

import { builderKey } from '../builderContext';
import NodeCard from '../parts/NodeCard.vue';
import NodeTargetField from '../parts/NodeTargetField.vue';
import { ACTION_LABELS, type ActionType, type SelectOption } from '../types';
import { firstValueFor } from '../workflowDefaults';

const props = defineProps<
    NodeProps<{
        action_type?: ActionType;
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

const actionType = computed(() => props.data.action_type ?? 'add_tag');

// All types show, also with no tag, list or sequence. The target field then
// tells the user to make one.
const actionTypes = Object.keys(ACTION_LABELS) as ActionType[];

const isAddSequence = computed(() => actionType.value === 'add_sequence');

const optionLabel = (option: SelectOption): string =>
    isAddSequence.value && option.status
        ? `${option.name} (${option.status})`
        : option.name;

const draftSequenceWarning = computed(() => {
    if (!isAddSequence.value || props.data.value == null) {
        return null;
    }

    const selected = builder.sequences.find(
        (option) => option.id === props.data.value,
    );

    if (selected && selected.status && selected.status !== 'live') {
        return 'Automations can only add contacts to live sequences. Activate this sequence first.';
    }

    return null;
});

const setActionType = (event: Event) => {
    const value = (event.target as HTMLSelectElement).value as ActionType;
    builder.updateNodeData(props.id, {
        action_type: value,
        value: firstValueFor(value, catalogs()),
    });
};

const setActionValue = (value: number | null) =>
    builder.updateNodeData(props.id, { value });
</script>

<template>
    <NodeCard
        :node-id="id"
        title="Action"
        :icon="PhPlay"
        accent="blue"
        :count="data.contactCount"
        :errors="data.errors"
        deletable
    >
        <template #handles>
            <Handle
                type="target"
                :position="Position.Top"
                class="!h-3 !w-3 !border-2 !border-blue-500 !bg-background"
            />
            <Handle
                type="source"
                :position="Position.Bottom"
                class="!h-3 !w-3 !border-2 !border-blue-500 !bg-background"
            />
        </template>

        <div class="mt-3 grid min-w-0 gap-2 text-sm">
            <label
                :for="`action-type-${id}`"
                class="text-xs font-medium text-muted-foreground"
            >
                Do
            </label>
            <select
                :id="`action-type-${id}`"
                class="nodrag w-full min-w-0 truncate rounded-md border border-border bg-background px-2 py-1.5 text-sm"
                :disabled="!builder.isEditable"
                :value="actionType"
                @change="setActionType"
            >
                <option v-for="type in actionTypes" :key="type" :value="type">
                    {{ ACTION_LABELS[type] }}
                </option>
            </select>
        </div>

        <NodeTargetField
            :node-id="id"
            :type="actionType"
            :value="data.value"
            :option-label="optionLabel"
            @change="setActionValue"
        />
        <p
            v-if="draftSequenceWarning"
            class="mt-2 text-xs font-medium text-rose-500"
        >
            {{ draftSequenceWarning }}
        </p>
    </NodeCard>
</template>
