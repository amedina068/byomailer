<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

import DeferredNumber from '@/components/sequences/DeferredNumber.vue';
import sequenceContacts from '@/routes/sequences/contacts';
import type { SequenceTotals } from '@/types/sequences';

const props = defineProps<{
    sequenceId: number;
    totals?: SequenceTotals;
}>();

const contactsUrl = (filter?: string): string =>
    sequenceContacts.index(
        props.sequenceId,
        filter ? { query: { filter } } : undefined,
    ).url;

const cards: {
    key: keyof SequenceTotals;
    label: string;
    description: string;
    filter?: string;
}[] = [
    {
        key: 'contacts',
        label: 'Contacts in sequence',
        description: 'Currently enrolled',
    },
    {
        key: 'completed',
        label: 'Completed',
        description: 'Finished the sequence',
        filter: 'completed',
    },
    {
        key: 'unsubscribed',
        label: 'Unsubscribed',
        description: 'Left via this sequence',
        filter: 'unsubscribed',
    },
    {
        key: 'clicked',
        label: 'Clicked',
        description: 'Engaged with emails',
        filter: 'clicked',
    },
];
</script>

<template>
    <div
        class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4"
        :aria-busy="totals === undefined"
    >
        <div
            v-for="card in cards"
            :key="card.key"
            class="rounded-(--bm-radius) border border-(--bm-border) bg-(--bm-surface) p-4 shadow-(--bm-shadow-xs)"
        >
            <p
                class="truncate text-[10px] font-semibold tracking-widest text-(--bm-text-3) uppercase"
            >
                {{ card.label }}
            </p>
            <p class="mt-1.5 text-2xl font-semibold text-(--bm-text-1)">
                <DeferredNumber :value="totals?.[card.key]" />
            </p>
            <div class="mt-3 flex items-center justify-between gap-2">
                <span class="text-xs text-(--bm-text-3)">
                    {{ card.description }}
                </span>
                <Link
                    :href="contactsUrl(card.filter)"
                    class="inline-flex touch-target items-center justify-center text-xs font-medium text-(--bm-accent) transition hover:underline"
                >
                    View more
                </Link>
            </div>
        </div>
    </div>
</template>
