<script setup lang="ts">
const props = withDefaults(
    defineProps<{
        /** The id of the element that gets the focus. */
        target?: string;
    }>(),
    { target: 'main-content' },
);

/**
 * Moves the focus to the target. The target needs tabindex="-1" so that it
 * can take the focus.
 */
const skip = (): void => {
    document.getElementById(props.target)?.focus();
};
</script>

<template>
    <a
        :href="`#${target}`"
        class="sr-only focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-[100] focus:px-3 focus:py-2 focus:text-sm focus:font-medium focus:outline-2 focus:outline-offset-2 focus:outline-[var(--bm-accent)]"
        style="
            background-color: var(--bm-surface);
            color: var(--bm-text-1);
            border: 1px solid var(--bm-border);
            border-radius: var(--bm-radius);
            box-shadow: var(--bm-shadow);
        "
        @click.prevent="skip"
    >
        Skip to main content
    </a>
</template>
