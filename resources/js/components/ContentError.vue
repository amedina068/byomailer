<script setup lang="ts">
import { PhBookOpen } from '@phosphor-icons/vue';
import { computed } from 'vue';

import InputError from '@/components/InputError.vue';
import { emailTemplates } from '@/routes/documentation/guides';

const props = defineProps<{
    message?: string;
    /** The id of the field, for the `<field>-error` id of InputError. */
    field?: string;
}>();

/** The error of a subject, a preview text or a body. A Liquid error links to the guide. */
const isLiquidError = computed(
    () => props.message?.includes('not valid Liquid') ?? false,
);

const liquidGuideHref = `${emailTemplates.url()}#liquid`;
</script>

<template>
    <div v-show="message" class="grid gap-1">
        <InputError :message="message" :field="field" />
        <a
            v-if="isLiquidError"
            :href="liquidGuideHref"
            target="_blank"
            rel="noopener"
            class="inline-flex w-fit items-center gap-1 text-sm hover:underline"
            style="color: var(--bm-accent)"
        >
            <PhBookOpen :size="14" aria-hidden="true" />
            Learn about Liquid
            <span class="sr-only">(opens in a new tab)</span>
        </a>
    </div>
</template>
