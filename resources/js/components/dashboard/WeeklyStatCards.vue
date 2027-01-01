<script setup lang="ts">
import {
    PhCheckCircle,
    PhCursorClick,
    PhPaperPlaneTilt,
    PhUserMinus,
    PhWarning,
} from '@phosphor-icons/vue';
import { computed } from 'vue';

export interface WeeklyStats {
    sent: number;
    delivered: number;
    unsubscribed: number;
    clicked: number;
    bounced: number;
}

const props = defineProps<{ stats: WeeklyStats }>();

const statCards = computed(() => [
    {
        label: 'Mails sent',
        value: props.stats.sent,
        icon: PhPaperPlaneTilt,
        color: '--bm-info',
        bg: 'var(--bm-info-dim)',
    },
    {
        label: 'Delivered',
        value: props.stats.delivered,
        icon: PhCheckCircle,
        color: '--bm-success',
        bg: 'var(--bm-success-dim)',
    },
    {
        label: 'Unsubscribes',
        value: props.stats.unsubscribed,
        icon: PhUserMinus,
        color: '--bm-error',
        bg: 'var(--bm-error-dim)',
    },
    {
        label: 'Clicks',
        value: props.stats.clicked,
        icon: PhCursorClick,
        color: '--bm-accent',
        bg: 'var(--bm-accent-dim)',
    },
    {
        label: 'Bounced',
        value: props.stats.bounced,
        icon: PhWarning,
        color: '--bm-warning',
        bg: 'var(--bm-warning-dim)',
    },
]);
</script>

<template>
    <div class="grid min-w-0 grid-cols-2 gap-4 lg:grid-cols-5">
        <div
            v-for="stat in statCards"
            :key="stat.label"
            class="p-5"
            style="
                background-color: var(--bm-surface);
                border: 1px solid var(--bm-border);
                border-radius: var(--bm-radius-md);
                box-shadow: var(--bm-shadow-xs);
            "
        >
            <div class="flex items-center gap-3">
                <div
                    class="flex h-10 w-10 shrink-0 items-center justify-center"
                    :style="{
                        backgroundColor: stat.bg,
                        borderRadius: 'var(--bm-radius)',
                    }"
                >
                    <component
                        :is="stat.icon"
                        :size="20"
                        :style="{ color: `var(${stat.color})` }"
                    />
                </div>
                <div>
                    <p
                        class="text-[10px] font-semibold tracking-widest uppercase"
                        style="color: var(--bm-text-3)"
                    >
                        {{ stat.label }}
                    </p>
                    <p
                        class="text-2xl font-bold tabular-nums"
                        style="
                            font-family: var(--bm-font-mono);
                            color: var(--bm-text-1);
                        "
                    >
                        {{ stat.value }}
                    </p>
                </div>
            </div>
            <p class="mt-2 text-xs" style="color: var(--bm-text-3)">
                Last 7 days
            </p>
        </div>
    </div>
</template>
