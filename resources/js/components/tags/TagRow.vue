<script setup lang="ts">
import { computed } from 'vue';

import { useDateFormat } from '@/composables/useDateFormat';

interface TagRowData {
    id: number;
    name: string;
    contacts_count?: number;
    created_at: string | null;
}

const props = defineProps<{
    tag: TagRowData;
}>();

const { formatDate, formatDateTime } = useDateFormat();

const createdLabel = computed(() => formatDate(props.tag.created_at));
</script>

<template>
    <tr class="bg-card/50">
        <td class="px-4 py-3 font-medium">
            <span class="block max-w-48 wrap-break-word sm:max-w-xs">{{
                tag.name
            }}</span>
        </td>
        <td class="px-4 py-3" style="font-family: var(--bm-font-mono)">
            {{ tag.contacts_count ?? 0 }}
        </td>
        <td
            class="px-4 py-3"
            style="font-family: var(--bm-font-mono); color: var(--bm-text-4)"
            :title="formatDateTime(tag.created_at)"
        >
            {{ createdLabel }}
        </td>
    </tr>
</template>
