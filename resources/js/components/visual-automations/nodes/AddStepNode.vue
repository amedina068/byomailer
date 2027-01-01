<script setup lang="ts">
import { PhPlus } from '@phosphor-icons/vue';
import type { NodeProps } from '@vue-flow/core';
import { Handle, Position } from '@vue-flow/core';
import { inject } from 'vue';

import { builderKey } from '../builderContext';

const props = defineProps<
    NodeProps<{
        sourceId: string;
        sourceHandle: string | null;
        label?: string;
        insertOnEdgeId?: string;
    }>
>();

const builder = inject(builderKey)!;

const handleClick = () => {
    if (!builder.isEditable) {
        return;
    }

    builder.openAddStepModal({
        sourceId: props.data.sourceId,
        sourceHandle: props.data.sourceHandle,
        insertOnEdgeId: props.data.insertOnEdgeId,
    });
};
</script>

<template>
    <!-- The same width as a step node, so the button is centered under it. -->
    <div
        v-if="builder.isEditable"
        class="flex w-[280px] flex-col items-center gap-1"
    >
        <Handle
            type="target"
            :position="Position.Top"
            class="!h-2 !w-2 !border-0 !bg-transparent"
        />

        <p v-if="data.label" class="text-xs font-medium text-muted-foreground">
            {{ data.label }}
        </p>

        <button
            type="button"
            :aria-label="
                data.label ? `Add step to the ${data.label} branch` : 'Add step'
            "
            class="nodrag flex h-9 w-9 items-center justify-center rounded-full border-2 border-dashed border-border bg-card text-muted-foreground transition-colors hover:border-primary hover:text-primary focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            @click="handleClick"
        >
            <PhPlus :size="16" />
        </button>
    </div>
</template>
