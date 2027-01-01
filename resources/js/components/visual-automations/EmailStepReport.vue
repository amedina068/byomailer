<script setup lang="ts">
import { EMAIL_STAT_LABELS, rateOf } from './emailNode';
import type { EmailStats } from './types';

export interface EmailStepRow {
    node_id: string;
    step: number;
    email_id: number | null;
    subject: string | null;
    stats: EmailStats;
}

defineProps<{ steps: EmailStepRow[] }>();

/** The numbers that also show a percent of the sent emails. */
const RATE_KEYS: Array<keyof EmailStats> = ['opened', 'clicked'];
</script>

<template>
    <section
        v-if="steps.length"
        class="rounded-[var(--bm-radius-md)] border"
        style="
            background-color: var(--bm-surface);
            border-color: var(--bm-border);
            box-shadow: var(--bm-shadow-xs);
        "
        aria-labelledby="email-steps-title"
    >
        <div class="border-b px-4 py-3" style="border-color: var(--bm-border)">
            <h2
                id="email-steps-title"
                class="text-sm font-semibold"
                style="color: var(--bm-text-1)"
            >
                Emails
            </h2>
            <p class="text-xs" style="color: var(--bm-text-3)">
                Each number counts contacts. A contact that entered again counts
                one time.
            </p>
        </div>
        <div
            class="overflow-x-auto"
            role="region"
            aria-label="Emails table"
            tabindex="0"
        >
            <table class="w-full min-w-[720px] text-sm">
                <thead>
                    <tr style="background-color: var(--bm-surface-2)">
                        <th
                            class="px-4 py-2.5 text-left text-[10px] font-semibold tracking-widest uppercase"
                            style="color: var(--bm-text-3)"
                        >
                            Step
                        </th>
                        <th
                            class="px-4 py-2.5 text-left text-[10px] font-semibold tracking-widest uppercase"
                            style="color: var(--bm-text-3)"
                        >
                            Subject
                        </th>
                        <th
                            v-for="item in EMAIL_STAT_LABELS"
                            :key="item.key"
                            class="px-4 py-2.5 text-right text-[10px] font-semibold tracking-widest uppercase"
                            style="color: var(--bm-text-3)"
                        >
                            {{ item.label }}
                        </th>
                        <th
                            class="px-4 py-2.5 text-right text-[10px] font-semibold tracking-widest uppercase"
                            style="color: var(--bm-text-3)"
                        >
                            Not sent
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in steps"
                        :key="row.node_id"
                        class="border-t"
                        style="border-color: var(--bm-border)"
                    >
                        <td
                            class="px-4 py-3 font-mono text-xs"
                            style="color: var(--bm-text-3)"
                        >
                            {{ row.step }}
                        </td>
                        <td
                            class="max-w-[240px] truncate px-4 py-3"
                            style="color: var(--bm-text-1)"
                            :title="row.subject ?? undefined"
                        >
                            {{ row.subject || 'No email yet' }}
                        </td>
                        <td
                            v-for="item in EMAIL_STAT_LABELS"
                            :key="item.key"
                            class="px-4 py-3 text-right font-mono tabular-nums"
                            style="color: var(--bm-text-1)"
                        >
                            {{ row.stats[item.key].toLocaleString() }}
                            <span
                                v-if="RATE_KEYS.includes(item.key)"
                                class="block text-[10px]"
                                style="color: var(--bm-text-4)"
                            >
                                {{
                                    rateOf(row.stats[item.key], row.stats.sent)
                                }}
                            </span>
                        </td>
                        <td
                            class="px-4 py-3 text-right font-mono tabular-nums"
                            style="color: var(--bm-text-1)"
                        >
                            {{ row.stats.failed.toLocaleString() }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</template>
