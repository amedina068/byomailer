<script setup lang="ts">
import { PhPlay } from '@phosphor-icons/vue';
import type { NodeProps } from '@vue-flow/core';
import { Handle, Position } from '@vue-flow/core';
import { computed, inject } from 'vue';

import { CLEARED_SETTINGS } from '../actionSettings';
import { builderKey } from '../builderContext';
import AttributeFields from '../parts/AttributeFields.vue';
import NodeCard from '../parts/NodeCard.vue';
import NodeTargetField from '../parts/NodeTargetField.vue';
import SendEmailFields from '../parts/SendEmailFields.vue';
import WebhookFields from '../parts/WebhookFields.vue';
import { ACTION_LABELS, type ActionType, type SelectOption } from '../types';
import { firstValueFor } from '../workflowDefaults';

const props = defineProps<
    NodeProps<{
        action_type?: ActionType;
        value?: number | null;
        url?: string;
        attribute_key?: string;
        attribute_value?: string;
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
    automations: builder.automations ?? [],
});

const actionType = computed(() => props.data.action_type ?? 'add_tag');

// All types show, also with no tag, list or sequence. The target field then
// tells the user to make one.
const actionTypes = Object.keys(ACTION_LABELS) as ActionType[];

const isAddSequence = computed(() => actionType.value === 'add_sequence');
const isStartAutomation = computed(
    () => actionType.value === 'start_automation',
);

const optionLabel = (option: SelectOption): string =>
    (isAddSequence.value || isStartAutomation.value) && option.status
        ? `${option.name} (${option.status})`
        : option.name;

// The engine skips a start of an automation that is not live.
const draftAutomationWarning = computed(() => {
    const selected = isStartAutomation.value
        ? builder.automations?.find((option) => option.id === props.data.value)
        : null;

    return selected?.status && selected.status !== 'live'
        ? 'This automation is a draft. Contacts skip this step until it is live.'
        : null;
});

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
        ...CLEARED_SETTINGS,
        action_type: value,
        value: firstValueFor(value, catalogs()),
    });
};

const setActionValue = (value: number | null) =>
    builder.updateNodeData(props.id, { value });

const setSettings = (updates: Record<string, unknown>) =>
    builder.updateNodeData(props.id, updates);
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
            v-if="draftSequenceWarning || draftAutomationWarning"
            class="mt-2 text-xs font-medium text-rose-500"
        >
            {{ draftSequenceWarning ?? draftAutomationWarning }}
        </p>
        <WebhookFields
            v-if="actionType === 'webhook'"
            :node-id="id"
            :url="data.url"
            @change="(url) => setSettings({ url })"
        />
        <SendEmailFields
            v-if="actionType === 'send_email'"
            :node-id="id"
            :value="data.value"
        />
        <AttributeFields
            v-if="actionType === 'set_attribute'"
            :node-id="id"
            :attribute-key="data.attribute_key"
            :attribute-value="data.attribute_value"
            @change="setSettings"
        />
        <p
            v-if="actionType === 'exit_automation'"
            class="mt-3 text-xs text-muted-foreground"
        >
            The contact leaves this automation here. The other open steps of the
            contact stop.
        </p>
    </NodeCard>
</template>
