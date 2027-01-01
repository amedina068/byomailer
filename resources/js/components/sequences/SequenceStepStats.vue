<script setup lang="ts">
import { computed } from 'vue';

import DeferredNumber from '@/components/sequences/DeferredNumber.vue';
import type { MailMetrics } from '@/types/sequences';

const props = defineProps<{
    metrics?: MailMetrics;
}>();

const stats = computed(() => [
    { label: 'Sent', value: props.metrics?.sent },
    { label: 'Delivered', value: props.metrics?.delivered },
    { label: 'Opened', value: props.metrics?.opened, hasRate: true },
    { label: 'Bounced', value: props.metrics?.bounced },
    { label: 'Unsub', value: props.metrics?.unsubscribed },
    ...(props.metrics?.complained
        ? [{ label: 'Complained', value: props.metrics.complained }]
        : []),
]);
</script>

<template>
    <div
        class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-(--bm-text-3)"
        :aria-busy="metrics === undefined"
    >
        <span v-for="stat in stats" :key="stat.label">
            {{ stat.label }}
            <DeferredNumber
                :value="stat.value"
                class="ml-1 text-(--bm-text-1)"
            />
            <span v-if="'hasRate' in stat" class="ml-1"
                >(<DeferredNumber :value="metrics?.open_rate" percent />)</span
            >
        </span>
    </div>
</template>
