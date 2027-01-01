<script setup lang="ts">
import { PhArrowSquareOut } from '@phosphor-icons/vue';
import { computed } from 'vue';

import type { LinkClickItem } from '@/lib/linkClicks';

const props = defineProps<{
    item: LinkClickItem;
    active?: boolean;
}>();

const emit = defineEmits<{
    select: [key: string];
}>();

const primaryLabel = computed(
    () => props.item.name ?? props.item.url ?? 'Unknown link',
);

/** Only a web URL becomes a link. Any other scheme stays out of the href. */
const secondaryUrl = computed(() =>
    props.item.name && /^https?:\/\//i.test(props.item.url ?? '')
        ? props.item.url
        : null,
);

const formatRate = (rate: number | null): string =>
    rate === null ? '—' : `${rate}%`;

const select = (): void => {
    emit('select', props.item.key);
};
</script>

<template>
    <tr
        class="cursor-pointer border-b border-(--bm-border) transition-colors hover:bg-(--bm-surface-2) has-[button:focus-visible]:bg-(--bm-surface-2)"
        :class="{ 'bg-(--bm-accent-bright-dim)': active }"
        @click="select"
    >
        <td class="max-w-0 min-w-48 px-5 py-3">
            <div class="flex min-w-0 items-center gap-2">
                <span
                    class="w-0.5 shrink-0 self-stretch rounded-full"
                    :class="active ? 'bg-(--bm-accent)' : 'bg-transparent'"
                    aria-hidden="true"
                />
                <div class="min-w-0">
                    <button
                        type="button"
                        :aria-pressed="active ? 'true' : 'false'"
                        class="block min-h-6 max-w-full cursor-pointer truncate rounded-sm text-left text-[13px] font-medium text-(--bm-text-1) focus-visible:outline-2 focus-visible:outline-(--bm-accent)"
                        :class="{
                            'font-(family-name:--bm-font-mono)': item.name,
                        }"
                        :title="primaryLabel"
                        @click.stop="select"
                    >
                        {{ primaryLabel }}
                    </button>
                    <a
                        v-if="secondaryUrl"
                        :href="secondaryUrl"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="flex min-w-0 items-center gap-1 py-1 text-xs text-(--bm-text-3) hover:text-(--bm-text-2) hover:underline"
                        :title="secondaryUrl"
                        @click.stop
                    >
                        <span class="truncate">{{ secondaryUrl }}</span>
                        <PhArrowSquareOut :size="12" class="shrink-0" />
                    </a>
                </div>
            </div>
        </td>
        <td
            class="px-5 py-3 text-right font-(family-name:--bm-font-mono) whitespace-nowrap text-(--bm-text-1) tabular-nums"
        >
            {{ item.unique_contacts.toLocaleString() }}
        </td>
        <td
            class="px-5 py-3 text-right font-(family-name:--bm-font-mono) whitespace-nowrap text-(--bm-text-2) tabular-nums"
        >
            {{ item.total_clicks.toLocaleString() }}
        </td>
        <td
            class="px-5 py-3 text-right font-(family-name:--bm-font-mono) whitespace-nowrap text-(--bm-text-2) tabular-nums"
        >
            {{ formatRate(item.click_rate) }}
        </td>
    </tr>
</template>
