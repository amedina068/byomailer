<script setup lang="ts">
import { computed } from 'vue';

/** One number of a deferred prop. It shows a skeleton until the number loads. */
const props = defineProps<{
    /** `undefined` while the prop loads. `null` when the number does not exist. */
    value: number | null | undefined;
    percent?: boolean;
}>();

const label = computed(() => {
    if (props.value === null || props.value === undefined) {
        return '—';
    }

    return props.percent ? `${props.value}%` : props.value.toLocaleString();
});
</script>

<template>
    <span class="font-(family-name:--bm-font-mono) tabular-nums">
        <span
            v-if="value === undefined"
            class="inline-block h-[0.8em] w-[2.5em] animate-pulse rounded-(--bm-radius-sm) bg-(--bm-border)"
            aria-hidden="true"
        />
        <template v-else>{{ label }}</template>
    </span>
</template>
