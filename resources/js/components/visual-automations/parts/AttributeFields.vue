<script setup lang="ts">
import { inject } from 'vue';

import { MAX_ATTRIBUTE_LENGTH } from '../actionSettings';
import { builderKey } from '../builderContext';

const props = defineProps<{
    nodeId: string;
    attributeKey: string | null | undefined;
    attributeValue: string | null | undefined;
}>();

const emit = defineEmits<{
    change: [updates: { attribute_key?: string; attribute_value?: string }];
}>();

const builder = inject(builderKey)!;

const valueOf = (event: Event): string =>
    (event.target as HTMLInputElement).value.trim();

const setKey = (event: Event) =>
    emit('change', { attribute_key: valueOf(event) });

const setValue = (event: Event) =>
    emit('change', { attribute_value: valueOf(event) });

const inputClass =
    'nodrag w-full min-w-0 rounded-md border border-border bg-background px-2 py-1.5 text-sm';
</script>

<template>
    <div class="mt-3 grid min-w-0 grid-cols-2 gap-2 text-sm">
        <div class="grid min-w-0 gap-2">
            <label
                :for="`attribute-key-${nodeId}`"
                class="text-xs font-medium text-muted-foreground"
            >
                Attribute
            </label>
            <input
                :id="`attribute-key-${nodeId}`"
                type="text"
                autocomplete="off"
                placeholder="plan"
                :maxlength="MAX_ATTRIBUTE_LENGTH"
                :disabled="!builder.isEditable"
                :class="inputClass"
                :value="props.attributeKey ?? ''"
                @change="setKey"
            />
        </div>
        <div class="grid min-w-0 gap-2">
            <label
                :for="`attribute-value-${nodeId}`"
                class="text-xs font-medium text-muted-foreground"
            >
                Value
            </label>
            <input
                :id="`attribute-value-${nodeId}`"
                type="text"
                autocomplete="off"
                placeholder="pro"
                :maxlength="MAX_ATTRIBUTE_LENGTH"
                :disabled="!builder.isEditable"
                :class="inputClass"
                :value="props.attributeValue ?? ''"
                @change="setValue"
            />
        </div>
    </div>
</template>
