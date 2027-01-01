<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { PhUsers } from '@phosphor-icons/vue';
import { type Component, computed, inject } from 'vue';

import { builderKey } from '../builderContext';

type Accent = 'amber' | 'blue' | 'purple' | 'emerald';

const props = defineProps<{
    nodeId: string;
    title: string;
    icon: Component;
    accent: Accent;
    /** The contacts that are at this step now. */
    count?: number;
    errors?: string[];
    deletable?: boolean;
}>();

const builder = inject(builderKey)!;

// Tailwind finds only literal class names, so each accent lists its classes.
const ACCENTS: Record<Accent, { border: string; chip: string; text: string }> =
    {
        amber: {
            border: 'border-amber-500/30 dark:border-amber-400/20',
            chip: 'bg-amber-500/10 text-amber-500',
            text: 'text-amber-700 dark:text-amber-400',
        },
        blue: {
            border: 'border-blue-500/30 dark:border-blue-400/20',
            chip: 'bg-blue-500/10 text-blue-500',
            text: 'text-blue-700 dark:text-blue-400',
        },
        purple: {
            border: 'border-purple-500/30 dark:border-purple-400/20',
            chip: 'bg-purple-500/10 text-purple-500',
            text: 'text-purple-700 dark:text-purple-400',
        },
        emerald: {
            border: 'border-emerald-500/30 dark:border-emerald-400/20',
            chip: 'bg-emerald-500/10 text-emerald-500',
            text: 'text-emerald-700 dark:text-emerald-400',
        },
    };

const style = computed(() => ACCENTS[props.accent]);
const hasErrors = computed(() => !!props.errors?.length);

const contactsUrl = computed(() =>
    builder.nodeContactsUrl ? builder.nodeContactsUrl(props.nodeId) : null,
);

const openContacts = () => {
    if (contactsUrl.value) {
        router.visit(contactsUrl.value);
    }
};
</script>

<template>
    <div
        class="w-[280px] rounded-[var(--bm-radius-md)] border bg-card p-4 text-left shadow-sm"
        :class="
            hasErrors
                ? 'border-[var(--bm-error)] ring-1 ring-[var(--bm-error)]'
                : style.border
        "
        :data-has-errors="hasErrors ? 'true' : undefined"
    >
        <slot name="handles" />

        <div class="flex items-center justify-between gap-3">
            <div class="flex min-w-0 items-center gap-2">
                <div
                    class="flex h-7 w-7 shrink-0 items-center justify-center rounded-[var(--bm-radius)]"
                    :class="style.chip"
                >
                    <component :is="icon" :size="16" />
                </div>
                <p
                    class="text-xs font-semibold tracking-wider uppercase"
                    :class="style.text"
                >
                    {{ title }}
                </p>
                <button
                    v-if="count"
                    type="button"
                    class="nodrag inline-flex items-center gap-1 rounded-[var(--bm-radius-sm)] border px-1.5 py-0.5 font-[family-name:var(--bm-font-mono)] text-xs font-medium tabular-nums hover:border-[var(--bm-border-hover)]"
                    style="
                        color: var(--bm-text-2);
                        background-color: var(--bm-surface-2);
                        border-color: var(--bm-border);
                    "
                    :aria-label="`${count} ${count === 1 ? 'contact is' : 'contacts are'} at this step. Show the contacts.`"
                    :disabled="!contactsUrl"
                    @click="openContacts"
                >
                    <PhUsers :size="12" />
                    {{ count }}
                </button>
            </div>
            <button
                v-if="deletable && builder.isEditable"
                type="button"
                class="nodrag text-xs font-medium text-muted-foreground underline-offset-2 hover:underline"
                @click="builder.confirmRemoveNode(nodeId)"
            >
                Delete
            </button>
        </div>

        <slot />

        <ul
            v-if="hasErrors"
            role="alert"
            class="mt-3 grid gap-1 text-xs font-medium"
            style="color: var(--bm-error)"
        >
            <li v-for="message in errors" :key="message">{{ message }}</li>
        </ul>
    </div>
</template>
