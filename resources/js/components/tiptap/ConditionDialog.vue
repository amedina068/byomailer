<script setup lang="ts">
import { computed, ref, watch } from 'vue';

import AttributeFilterEditor from '@/components/newsletters/filters/AttributeFilterEditor.vue';
import { FIELD_CLASS } from '@/components/newsletters/filters/filterDefaults';
import ValueListFilterEditor from '@/components/newsletters/filters/ValueListFilterEditor.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useConditionOptions } from '@/composables/useConditionOptions';
import {
    defaultConditionFilter,
    type ConditionCategory,
    type ConditionFilter,
    type ConditionOptions,
    type ConditionValue,
    type StoredCondition,
} from '@/lib/conditionFilters';
import { isConditionComplete } from '@/lib/conditionState';
import { index as attributesIndex } from '@/routes/attributes';
import { index as listsIndex } from '@/routes/lists';
import { index as segmentsIndex } from '@/routes/segments';
import { index as tagsIndex } from '@/routes/tags';
import type { FilterConnector, FilterMode } from '@/types/newsletters';

const props = defineProps<{
    open: boolean;
    /** The condition of the section to edit. Leave it out for a new section. */
    initial?: StoredCondition | null;
}>();

const emit = defineEmits<{
    'update:open': [open: boolean];
    apply: [value: ConditionValue];
}>();

type OptionKey = Exclude<keyof ConditionOptions, 'truncated'>;

/** The order of this list sets the category of a new filter. */
const CATEGORIES: {
    value: ConditionCategory;
    label: string;
    key: OptionKey;
}[] = [
    { value: 'tags', label: 'Tags', key: 'tags' },
    { value: 'lists', label: 'Lists', key: 'lists' },
    { value: 'topics', label: 'Topics', key: 'topics' },
    { value: 'attributes', label: 'Contact attributes', key: 'attribute_keys' },
];

const EMPTY_STATES: {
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
    {
        key: 'segments',
        text: 'You have no segments yet.',
        link: 'Create one under Segments',
        href: segmentsIndex().url,
    },
];

const { options, error, refresh } = useConditionOptions();

const mode = ref<'filters' | 'segment'>('filters');
const filters = ref<ConditionFilter[]>([]);
const segmentId = ref(0);
const ready = ref(false);

const hasOptions = (key: OptionKey): boolean =>
    (options.value?.[key].length ?? 0) > 0;

const available = computed(() => CATEGORIES.filter((c) => hasOptions(c.key)));
const emptyStates = computed(() =>
    options.value ? EMPTY_STATES.filter((state) => !hasOptions(state.key)) : [],
);

// The editors of the audience step ask for ids that a condition does not use.
const tagOptions = computed(() =>
    (options.value?.tags ?? []).map((tag, index) => ({
        id: index + 1,
        name: tag.name,
    })),
);
const topicOptions = computed(() =>
    (options.value?.topics ?? []).map((topic) => ({ ...topic, list_id: 0 })),
);

const value = computed<ConditionValue>(() =>
    mode.value === 'segment' ? { segment_id: segmentId.value } : filters.value,
);
const reason = computed(() => isConditionComplete(value.value).reason);
const canApply = computed(() => ready.value && reason.value === null);

const newFilter = (connector: FilterConnector = 'and'): ConditionFilter =>
    defaultConditionFilter(available.value[0].value, connector);

const start = (): void => {
    const initial = props.initial;
    const segment =
        typeof initial === 'object' &&
        initial !== null &&
        !Array.isArray(initial)
            ? initial
            : null;

    mode.value = segment ? 'segment' : 'filters';
    segmentId.value = segment?.segment_id ?? 0;
    filters.value = Array.isArray(initial)
        ? JSON.parse(JSON.stringify(initial))
        : available.value.length > 0
          ? [newFilter()]
          : [];
    ready.value = true;
};

/** Load the options again on each open, so a tag made in another tab shows. */
const loadAndStart = async (): Promise<void> => {
    ready.value = false;
    await refresh();

    if (props.open && options.value) {
        start();
    }
};

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            void loadAndStart();
        }
    },
    { immediate: true },
);

const changeCategory = (index: number, category: ConditionCategory): void => {
    filters.value[index] = defaultConditionFilter(
        category,
        filters.value[index].connector,
    );
};

const changeField = (
    index: number,
    field: { connector: FilterConnector } | { mode: FilterMode },
): void => {
    filters.value[index] = {
        ...filters.value[index],
        ...field,
    } as ConditionFilter;
};

const apply = (): void => {
    if (!canApply.value) {
        return;
    }

    emit('apply', JSON.parse(JSON.stringify(value.value)));
    emit('update:open', false);
};
</script>

<template>
    <Dialog
        :open="open"
        @update:open="(next: boolean) => emit('update:open', next)"
    >
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle>Who sees this section?</DialogTitle>
                <DialogDescription>
                    Only the contacts that match see this section. The other
                    contacts get the email without it.
                </DialogDescription>
            </DialogHeader>

            <div v-if="!ready && error" class="space-y-2">
                <p role="alert" class="text-sm text-destructive">
                    {{ error }}
                </p>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="loadAndStart"
                >
                    Try again
                </Button>
            </div>

            <p v-else-if="!ready" class="text-sm text-muted-foreground">
                Loading the options…
            </p>

            <div v-else class="space-y-4">
                <fieldset class="grid gap-2">
                    <legend class="mb-1 text-sm font-medium">
                        Show this section to
                    </legend>
                    <label class="flex items-center gap-2 text-sm">
                        <input
                            v-model="mode"
                            type="radio"
                            name="condition-who"
                            value="filters"
                        />
                        Contacts that match filters
                    </label>
                    <label class="flex items-center gap-2 text-sm">
                        <input
                            v-model="mode"
                            type="radio"
                            name="condition-who"
                            value="segment"
                        />
                        Contacts in a segment
                    </label>
                </fieldset>

                <div v-if="mode === 'filters'" class="space-y-3">
                    <div
                        v-for="(filter, index) in filters"
                        :key="index"
                        class="space-y-3 rounded-md border border-border p-4"
                    >
                        <div class="grid gap-3 md:grid-cols-3 md:items-end">
                            <div v-if="index > 0" class="grid gap-1">
                                <label
                                    class="text-sm font-medium"
                                    :for="`condition-connector-${index}`"
                                    >Connector</label
                                >
                                <select
                                    :id="`condition-connector-${index}`"
                                    :value="filter.connector"
                                    :class="FIELD_CLASS"
                                    @change="
                                        changeField(index, {
                                            connector: (
                                                $event.target as HTMLSelectElement
                                            ).value as FilterConnector,
                                        })
                                    "
                                >
                                    <option value="and">AND</option>
                                    <option value="or">OR</option>
                                </select>
                            </div>
                            <div class="grid gap-1">
                                <label
                                    class="text-sm font-medium"
                                    :for="`condition-category-${index}`"
                                    >Category</label
                                >
                                <select
                                    :id="`condition-category-${index}`"
                                    :value="filter.category"
                                    :class="FIELD_CLASS"
                                    @change="
                                        changeCategory(
                                            index,
                                            ($event.target as HTMLSelectElement)
                                                .value as ConditionCategory,
                                        )
                                    "
                                >
                                    <option
                                        v-for="category in CATEGORIES"
                                        :key="category.value"
                                        :value="category.value"
                                        :disabled="!hasOptions(category.key)"
                                    >
                                        {{ category.label
                                        }}{{
                                            hasOptions(category.key)
                                                ? ''
                                                : ' (none yet)'
                                        }}
                                    </option>
                                </select>
                            </div>
                            <div class="grid gap-1">
                                <label
                                    class="text-sm font-medium"
                                    :for="`condition-mode-${index}`"
                                    >Match mode</label
                                >
                                <select
                                    :id="`condition-mode-${index}`"
                                    :value="filter.mode"
                                    :class="FIELD_CLASS"
                                    @change="
                                        changeField(index, {
                                            mode: (
                                                $event.target as HTMLSelectElement
                                            ).value as FilterMode,
                                        })
                                    "
                                >
                                    <option value="all">Matches all</option>
                                    <option value="any">Matches any</option>
                                    <option value="none">
                                        Does not match any
                                    </option>
                                </select>
                            </div>
                        </div>

                        <AttributeFilterEditor
                            v-if="filter.category === 'attributes'"
                            :filter="filter"
                            :index="index"
                            :attribute-keys="options?.attribute_keys ?? []"
                            :processing="false"
                            @update:filter="(next) => (filters[index] = next)"
                        />
                        <ValueListFilterEditor
                            v-else
                            :filter="filter"
                            :index="index"
                            :processing="false"
                            :tags="tagOptions"
                            :lists="options?.lists ?? []"
                            :topics="topicOptions"
                            @update:filter="(next) => (filters[index] = next)"
                        />

                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            :aria-label="`Remove filter ${index + 1}`"
                            @click="filters.splice(index, 1)"
                        >
                            Remove filter
                        </Button>
                    </div>

                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="available.length === 0"
                        @click="filters.push(newFilter())"
                    >
                        Add filter
                    </Button>
                </div>

                <div v-else class="grid gap-1">
                    <label class="text-sm font-medium" for="condition-segment"
                        >Segment</label
                    >
                    <select
                        id="condition-segment"
                        v-model.number="segmentId"
                        :class="FIELD_CLASS"
                    >
                        <option :value="0" disabled>Select a segment</option>
                        <option
                            v-for="segment in options?.segments ?? []"
                            :key="segment.id"
                            :value="segment.id"
                            :disabled="segment.archived"
                        >
                            {{ segment.name
                            }}{{ segment.archived ? ' (archived)' : '' }}
                        </option>
                    </select>
                </div>

                <ul
                    v-if="emptyStates.length > 0"
                    class="space-y-1 text-sm text-muted-foreground"
                >
                    <li v-for="state in emptyStates" :key="state.key">
                        {{ state.text }}
                        <a
                            :href="state.href"
                            target="_blank"
                            rel="noopener"
                            class="text-foreground underline underline-offset-2"
                            >{{ state.link
                            }}<span class="sr-only">
                                (opens in a new tab)</span
                            ></a
                        >.
                    </li>
                </ul>
            </div>

            <DialogFooter class="items-center gap-2">
                <p
                    v-if="ready && reason"
                    id="condition-dialog-reason"
                    class="text-sm text-muted-foreground sm:mr-auto"
                >
                    {{ reason }}
                </p>
                <DialogClose as-child>
                    <Button type="button" variant="outline">Cancel</Button>
                </DialogClose>
                <Button
                    type="button"
                    :disabled="!canApply"
                    :aria-describedby="
                        ready && reason ? 'condition-dialog-reason' : undefined
                    "
                    @click="apply"
                >
                    Apply
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
