<script setup lang="ts">
import { computed } from 'vue';

import InputError from '@/components/InputError.vue';

import {
    REENTRY_MAX_WAIT_DAYS,
    REENTRY_OPTIONS,
    type ReentryMode,
} from './types';

const props = defineProps<{
    disabled?: boolean;
    errors?: { reentry?: string; reentry_wait_days?: string };
}>();

const reentry = defineModel<ReentryMode>('reentry', { required: true });
const waitDays = defineModel<number | null>('waitDays', { required: true });

const mode = computed({
    get: () => reentry.value,
    set: (next: ReentryMode) => {
        reentry.value = next;
        // The wait has no meaning for "Only one time". "Again" starts at once.
        waitDays.value = next === 'after_exit' ? (waitDays.value ?? 0) : null;
    },
});

const onWaitInput = (event: Event) => {
    const raw = (event.target as HTMLInputElement).value;
    waitDays.value = raw === '' ? null : Number(raw);
};

const waitLabel = computed(() => {
    const days = waitDays.value ?? 0;

    return days === 1 ? 'day' : 'days';
});

const fieldClass =
    'rounded-[var(--bm-radius)] border border-[var(--bm-border)] bg-[var(--bm-surface)] px-3 py-2 text-sm text-[var(--bm-text-1)] disabled:opacity-60';
</script>

<template>
    <fieldset
        class="grid gap-3 rounded-[var(--bm-radius-md)] border border-[var(--bm-border)] bg-[var(--bm-surface-2)] p-4"
        :disabled="props.disabled"
        aria-describedby="reentry-summary"
    >
        <legend
            class="px-1 text-[10px] font-semibold tracking-[1px] text-[var(--bm-text-3)] uppercase"
        >
            Re-entry
        </legend>

        <div class="flex flex-wrap items-end gap-4">
            <div class="grid min-w-56 gap-1.5">
                <label
                    for="reentry"
                    class="text-sm font-medium text-[var(--bm-text-1)]"
                >
                    A contact can enter
                </label>
                <select
                    id="reentry"
                    v-model="mode"
                    name="reentry"
                    :class="fieldClass"
                >
                    <option
                        v-for="option in REENTRY_OPTIONS"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </select>
            </div>

            <div v-if="mode === 'after_exit'" class="grid gap-1.5">
                <label
                    for="reentry-wait-days"
                    class="text-sm font-medium text-[var(--bm-text-1)]"
                >
                    Minimum wait
                </label>
                <div class="flex items-center gap-2">
                    <input
                        id="reentry-wait-days"
                        name="reentry_wait_days"
                        type="number"
                        inputmode="numeric"
                        min="0"
                        :max="REENTRY_MAX_WAIT_DAYS"
                        step="1"
                        :value="waitDays ?? ''"
                        :class="[fieldClass, 'w-24 font-mono']"
                        aria-describedby="reentry-wait-hint"
                        @input="onWaitInput"
                    />
                    <span class="text-sm text-[var(--bm-text-2)]">days</span>
                </div>
            </div>
        </div>

        <p id="reentry-summary" class="text-sm text-[var(--bm-text-2)]">
            <template v-if="mode !== 'after_exit'">
                A contact enters this automation one time only.
            </template>
            <template v-else-if="!waitDays">
                A contact can enter again as soon as the earlier run ends.
            </template>
            <template v-else>
                A contact can enter again
                <span class="font-mono">{{ waitDays }}</span>
                {{ waitLabel }} after the earlier run ends.
            </template>
            <span
                v-if="mode === 'after_exit'"
                id="reentry-wait-hint"
                class="text-[var(--bm-text-3)]"
            >
                Enter <span class="font-mono">0</span> to
                <span class="font-mono">{{ REENTRY_MAX_WAIT_DAYS }}</span>. A
                contact is never in this automation two times at once.
            </span>
        </p>

        <InputError :message="props.errors?.reentry" />
        <InputError :message="props.errors?.reentry_wait_days" />
    </fieldset>
</template>
