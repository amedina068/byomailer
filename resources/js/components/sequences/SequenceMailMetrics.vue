<script setup lang="ts">
import DeferredNumber from '@/components/sequences/DeferredNumber.vue';
import type { MailMetrics } from '@/types/sequences';

defineProps<{
    metrics?: MailMetrics;
}>();

const cards: { key: keyof MailMetrics; label: string; percent?: boolean }[] = [
    { key: 'sent', label: 'Sent' },
    { key: 'delivered', label: 'Delivered' },
    { key: 'delivery_rate', label: 'Deliverability', percent: true },
    { key: 'opened', label: 'Opened' },
    { key: 'open_rate', label: 'Open rate', percent: true },
    { key: 'pending', label: 'Pending' },
    { key: 'bounced', label: 'Bounced' },
    { key: 'unsubscribed', label: 'Unsubscribed' },
    { key: 'complained', label: 'Complained' },
];
</script>

<template>
    <div
        class="overflow-hidden rounded-(--bm-radius-md) border border-(--bm-border) bg-(--bm-surface) shadow-(--bm-shadow-xs)"
        :aria-busy="metrics === undefined"
    >
        <div
            class="flex items-center justify-between gap-3 border-b border-(--bm-border) px-5 py-3"
        >
            <h2 class="text-sm font-semibold text-(--bm-text-1)">
                Email performance
            </h2>
            <p
                class="font-(family-name:--bm-font-mono) text-xs text-(--bm-text-3)"
            >
                <DeferredNumber :value="metrics?.total" /> total
            </p>
        </div>
        <div class="grid grid-cols-2 gap-3 p-4 sm:grid-cols-3 lg:grid-cols-5">
            <div
                v-for="card in cards"
                :key="card.key"
                class="rounded-(--bm-radius) border border-(--bm-border) bg-(--bm-base) px-3.5 py-3"
            >
                <p
                    class="truncate text-[10px] font-semibold tracking-widest text-(--bm-text-3) uppercase"
                >
                    {{ card.label }}
                </p>
                <p class="mt-1.5 text-xl font-semibold text-(--bm-text-1)">
                    <DeferredNumber
                        :value="metrics?.[card.key]"
                        :percent="card.percent"
                    />
                </p>
            </div>
        </div>
    </div>
</template>
