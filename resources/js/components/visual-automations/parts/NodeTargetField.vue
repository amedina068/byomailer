<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, inject } from 'vue';

import { index as listsIndex, create as listsCreate } from '@/routes/lists';
import { create as segmentsCreate } from '@/routes/segments';
import { create as sequencesCreate } from '@/routes/sequences';
import { index as tagsIndex } from '@/routes/tags';
import { create as automationsCreate } from '@/routes/visual-automations';

import { builderKey } from '../builderContext';
import type { SelectOption } from '../types';
import { optionsFor, targetKind, type TargetKind } from '../workflowDefaults';

const props = defineProps<{
    nodeId: string;
    /** The trigger, action or condition type. */
    type: string;
    value: number | null | undefined;
    /** A trigger can match any list, tag or sequence. */
    allowAny?: boolean;
    optionLabel?: (option: SelectOption) => string;
    /** The label of the field. The default is "Target". */
    fieldLabel?: string;
    /** The text of the empty option, when allowAny is set. */
    anyLabel?: string;
}>();

const emit = defineEmits<{ change: [value: number | null] }>();

const builder = inject(builderKey)!;

const KINDS: Record<
    TargetKind,
    { plural: string; action: string; href: () => string }
> = {
    tag: {
        plural: 'tags',
        action: 'Create a tag',
        href: () => tagsIndex().url,
    },
    list: {
        plural: 'lists',
        action: 'Create a list',
        href: () => listsCreate().url,
    },
    topic: {
        plural: 'topics',
        action: 'Add a topic to a list',
        href: () => listsIndex().url,
    },
    sequence: {
        plural: 'sequences',
        action: 'Create a sequence',
        href: () => sequencesCreate().url,
    },
    automation: {
        plural: 'other automations',
        action: 'Create an automation',
        href: () => automationsCreate().url,
    },
    segment: {
        plural: 'segments',
        action: 'Create a segment',
        href: () => segmentsCreate().url,
    },
};

const catalogs = computed(() => ({
    lists: builder.lists,
    tags: builder.tags,
    topics: builder.topics ?? [],
    sequences: builder.sequences,
    automations: builder.automations ?? [],
    segments: builder.segments ?? [],
}));

const options = computed(() => optionsFor(props.type, catalogs.value));

const kind = computed(() => targetKind(props.type));

const info = computed(() => (kind.value ? KINDS[kind.value] : null));

const label = (option: SelectOption): string =>
    props.optionLabel ? props.optionLabel(option) : option.name;

const selected = computed(() =>
    props.value != null ? String(props.value) : '',
);

const onChange = (event: Event) => {
    const raw = (event.target as HTMLSelectElement).value;
    emit('change', raw === '' ? null : Number(raw));
};
</script>

<template>
    <div v-if="info" class="mt-3 grid min-w-0 gap-2 text-sm">
        <label
            :for="`target-${nodeId}`"
            class="text-xs font-medium text-muted-foreground"
        >
            {{ fieldLabel ?? 'Target' }}
        </label>
        <select
            v-if="options.length || allowAny"
            :id="`target-${nodeId}`"
            class="nodrag w-full min-w-0 truncate rounded-md border border-border bg-background px-2 py-1.5 text-sm"
            :disabled="!builder.isEditable"
            :value="selected"
            @change="onChange"
        >
            <option v-if="allowAny" value="">
                {{ anyLabel ?? `Any ${kind}` }}
            </option>
            <option
                v-for="option in options"
                :key="option.id"
                :value="String(option.id)"
                :title="label(option)"
            >
                {{ label(option) }}
            </option>
        </select>
        <div
            v-if="!options.length"
            class="rounded-md border border-dashed border-border px-2 py-1.5 text-xs text-muted-foreground"
        >
            <p>No {{ info.plural }} yet.</p>
            <Link
                :href="info.href()"
                class="nodrag font-medium text-primary underline-offset-2 hover:underline"
            >
                {{ info.action }}
            </Link>
        </div>
    </div>
</template>
