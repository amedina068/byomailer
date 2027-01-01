<script setup lang="ts">
import { computed } from 'vue';

import type { ConditionOptions } from '@/lib/conditionFilters';
import { index as attributesIndex } from '@/routes/attributes';
import { index as listsIndex } from '@/routes/lists';
import { index as segmentsIndex } from '@/routes/segments';
import { index as tagsIndex } from '@/routes/tags';

const props = defineProps<{
    options: ConditionOptions;
    /** True while the author picks filters. Then each empty category gets a line. */
    showCategories: boolean;
}>();

type OptionKey = Exclude<keyof ConditionOptions, 'truncated'>;

const CATEGORY_LINES: {
    key: OptionKey;
    text: string;
    link: string;
    href: string;
}[] = [
    {
        key: 'tags',
        text: 'You have no tags yet.',
        link: 'Create one under Tags',
        href: tagsIndex().url,
    },
    {
        key: 'lists',
        text: 'You have no lists yet.',
        link: 'Create one under Lists',
        href: listsIndex().url,
    },
    {
        key: 'topics',
        text: 'You have no topics yet.',
        link: 'Add one to a list under Lists',
        href: listsIndex().url,
    },
    {
        key: 'attribute_keys',
        text: 'You have no contact attributes yet.',
        link: 'Add one under Attributes',
        href: attributesIndex().url,
    },
];

/** The segment line shows in both modes, because the segment choice is disabled while no segment can be picked. */
const lines = computed(() => {
    const result = props.showCategories
        ? CATEGORY_LINES.filter((line) => props.options[line.key].length === 0)
        : [];

    if (!props.options.segments.some((segment) => !segment.archived)) {
        result.push({
            key: 'segments',
            text:
                props.options.segments.length === 0
                    ? 'You have no segments yet.'
                    : 'All your segments are archived.',
            link: 'Create one under Segments',
            href: segmentsIndex().url,
        });
    }

    return result;
});
</script>

<template>
    <ul v-if="lines.length > 0" class="space-y-1 text-sm text-muted-foreground">
        <li v-for="line in lines" :key="line.key">
            {{ line.text }}
            <a
                :href="line.href"
                target="_blank"
                rel="noopener"
                class="text-foreground underline underline-offset-2"
                >{{ line.link
                }}<span class="sr-only"> (opens in a new tab)</span></a
            >.
        </li>
    </ul>
</template>
