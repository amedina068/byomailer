<script setup lang="ts">
import { computed } from 'vue';

import { fieldErrorId } from '@/lib/fieldErrors';

const props = defineProps<{
    message?: string;
    /** The id of the field that this message describes. */
    field?: string;
}>();

const id = computed(() =>
    props.field ? fieldErrorId(props.field) : undefined,
);
</script>

<template>
    <div v-show="message" data-input-error>
        <p :id="id" role="alert" class="text-sm text-red-600 dark:text-red-500">
            {{ message }}
        </p>
    </div>
</template>
