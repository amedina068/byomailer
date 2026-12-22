<script setup lang="ts">
import { PhLightning } from '@phosphor-icons/vue';
import type { NodeProps } from '@vue-flow/core';
import { Handle, Position } from '@vue-flow/core';
import { computed, inject } from 'vue';

import { builderKey } from '../builderContext';
import NodeCard from '../parts/NodeCard.vue';
import NodeTargetField from '../parts/NodeTargetField.vue';
import TriggerDetails from '../parts/TriggerDetails.vue';
import { TRIGGER_LABELS, type TriggerType } from '../types';
import { firstValueFor, targetKind } from '../workflowDefaults';

const props = defineProps<
    NodeProps<{
        trigger_type?: TriggerType;
        value?: number | null;
        attribute_key?: string | null;
        link_name?: string | null;
        contactCount?: number;
        errors?: string[];
    }>
>();

const builder = inject(builderKey)!;

const triggerType = computed(
    () => props.data.trigger_type ?? 'contact_added_to_list',
);

// All types show. With no target, the trigger matches any list, tag or
// sequence, and the target field shows "Any list" as a visible choice.
const triggerTypes = Object.keys(TRIGGER_LABELS) as TriggerType[];

// A trigger can go only when another trigger stays.
const deletable = computed(() => (builder.triggerCount ?? 1) > 1);

const setTriggerType = (event: Event) => {
    const value = (event.target as HTMLSelectElement).value as TriggerType;
    builder.updateNodeData(props.id, {
        trigger_type: value,
        attribute_key: null,
        link_name: null,
        value: firstValueFor(value, {
            lists: builder.lists,
            tags: builder.tags,
            topics: builder.topics ?? [],
            sequences: builder.sequences,
        }),
    });
};

const setTriggerValue = (value: number | null) =>
    builder.updateNodeData(props.id, { value });
</script>

<template>
    <NodeCard
        :node-id="id"
        title="Trigger"
        :icon="PhLightning"
        accent="amber"
        :errors="data.errors"
        :deletable="deletable"
    >
        <template #handles>
            <Handle
                type="source"
                :position="Position.Bottom"
                class="!h-3 !w-3 !border-2 !border-amber-500 !bg-background"
            />
        </template>

        <div class="mt-3 grid min-w-0 gap-2 text-sm">
            <label
                :for="`trigger-type-${id}`"
                class="text-xs font-medium text-muted-foreground"
            >
                When
            </label>
            <select
                :id="`trigger-type-${id}`"
                class="nodrag w-full min-w-0 truncate rounded-md border border-border bg-background px-2 py-1.5 text-sm"
                :disabled="!builder.isEditable"
                :value="triggerType"
                @change="setTriggerType"
            >
                <option v-for="type in triggerTypes" :key="type" :value="type">
                    {{ TRIGGER_LABELS[type] }}
                </option>
            </select>
        </div>

        <NodeTargetField
            v-if="targetKind(triggerType)"
            :node-id="id"
            :type="triggerType"
            :value="data.value"
            allow-any
            @change="setTriggerValue"
        />
        <TriggerDetails
            v-else
            :node-id="id"
            :type="triggerType"
            :attribute-key="data.attribute_key ?? null"
            :link-name="data.link_name ?? null"
        />
    </NodeCard>
</template>
