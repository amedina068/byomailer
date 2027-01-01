<script setup lang="ts">
import { PhCurrencyDollar } from '@phosphor-icons/vue';

export interface MonthlySesCost {
    emails_sent: number;
    estimated_cost: number;
}

defineProps<{ cost: MonthlySesCost }>();
</script>

<template>
    <div
        class="p-5"
        style="
            background-color: var(--bm-surface);
            border: 1px solid var(--bm-border);
            border-radius: var(--bm-radius-md);
            box-shadow: var(--bm-shadow-xs);
        "
    >
        <div class="mb-4 flex items-center gap-3">
            <div
                class="flex h-10 w-10 shrink-0 items-center justify-center"
                style="
                    background-color: var(--bm-accent-dim);
                    border-radius: var(--bm-radius);
                "
            >
                <PhCurrencyDollar :size="20" style="color: var(--bm-accent)" />
            </div>
            <div>
                <h2
                    class="text-base font-semibold"
                    style="color: var(--bm-text-1)"
                >
                    Month SES costs
                </h2>
                <p class="text-xs" style="color: var(--bm-text-3)">
                    Estimated at the SES à la carte rate of $0.10 per 1,000
                    emails
                </p>
            </div>
        </div>
        <div class="grid grid-cols-2 gap-4">
            <div>
                <p
                    class="text-[10px] font-semibold tracking-widest uppercase"
                    style="color: var(--bm-text-3)"
                >
                    Emails sent
                </p>
                <p
                    class="text-2xl font-bold tabular-nums"
                    style="
                        font-family: var(--bm-font-mono);
                        color: var(--bm-text-1);
                    "
                >
                    {{ cost.emails_sent.toLocaleString() }}
                </p>
            </div>
            <div>
                <p
                    class="text-[10px] font-semibold tracking-widest uppercase"
                    style="color: var(--bm-text-3)"
                >
                    Estimated cost
                </p>
                <p
                    class="text-2xl font-bold tabular-nums"
                    style="
                        font-family: var(--bm-font-mono);
                        color: var(--bm-accent);
                    "
                >
                    ${{ cost.estimated_cost.toFixed(2) }}
                </p>
            </div>
        </div>
    </div>
</template>
