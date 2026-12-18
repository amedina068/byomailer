<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';

import AttributeFilterEditor from '@/components/newsletters/filters/AttributeFilterEditor.vue';
import {
    CATEGORY_OPTIONS,
    CONNECTOR_OPTIONS,
    FIELD_CLASS,
    MODE_OPTIONS,
} from '@/components/newsletters/filters/filterDefaults';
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
import { useCloseOnBack } from '@/composables/useCloseOnBack';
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
import type { FilterConnector, FilterMode } from '@/types/newsletters';

import ConditionEmptyStates from './ConditionEmptyStates.vue';

const props = defineProps<{
    open: boolean;
    /** The condition of the section to edit. Leave it out for a new section. */
    initial?: StoredCondition | null;
}>();

const emit = defineEmits<{
    'update:open': [open: boolean];
    apply: [value: ConditionValue];
}>();

// The browser Back button closes the dialog and keeps the page.
useCloseOnBack(
    () => props.open,
    () => emit('update:open', false),
);

type OptionKey = Exclude<keyof ConditionOptions, 'truncated'>;

const OPTION_KEYS: Record<ConditionCategory, OptionKey> = {
    tags: 'tags',
    lists: 'lists',
    topics: 'topics',
    attributes: 'attribute_keys',
};

/** The order of this list sets the category of a new filter. */
const CATEGORIES = (
    ['tags', 'lists', 'topics', 'attributes'] as ConditionCategory[]
).map((value) => ({
    value,
    key: OPTION_KEYS[value],
    label: CATEGORY_OPTIONS.find((option) => option.value === value)!.label,
}));

const NO_CATEGORY_REASON =
    'Create a tag, list or segment first. See the links below.';

const { options, error, refresh } = useConditionOptions();

const mode = ref<'filters' | 'segment'>('filters');
const filters = ref<ConditionFilter[]>([]);
const segmentId = ref(0);
const ready = ref(false);
/** One stable key for each filter row, so a remove keeps the editor state. */
const rowKeys = ref<number[]>([]);
let nextRowKey = 0;

const hasOptions = (key: OptionKey): boolean =>
    (options.value?.[key].length ?? 0) > 0;

const available = computed(() => CATEGORIES.filter((c) => hasOptions(c.key)));
const canPickSegment = computed(
    () => options.value?.segments.some((segment) => !segment.archived) ?? false,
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
const reason = computed(() =>
    mode.value === 'filters' &&
    filters.value.length === 0 &&
    available.value.length === 0
        ? NO_CATEGORY_REASON
        : isConditionComplete(value.value).reason,
);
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
    rowKeys.value = filters.value.map(() => nextRowKey++);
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

const addFilter = (): void => {
    filters.value.push(newFilter());
    rowKeys.value.push(nextRowKey++);
};

/** Move the focus to the next row, or to "Add filter" after the last row. */
const removeFilter = async (index: number): Promise<void> => {
    filters.value.splice(index, 1);
    rowKeys.value.splice(index, 1);
    await nextTick();

    const target =
        index < filters.value.length
            ? document.querySelector<HTMLElement>(
                  `#condition-filter-${index} select`,
              )
            : document.getElementById('condition-add-filter');
    target?.focus();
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
        <!--
            A flex column: the header and the footer keep their size, and only
            the body scrolls. Apply stays at the bottom of the dialog box.
        -->
        <DialogContent
            class="flex max-h-[90dvh] flex-col gap-0 overflow-hidden p-0 sm:max-w-2xl"
        >
            <DialogHeader class="shrink-0 px-6 pt-6 pb-4">
                <DialogTitle>Who sees this section?</DialogTitle>
                <DialogDescription>
                    Only the contacts that match see this section. The other
                    contacts get the email without it.
                </DialogDescription>
            </DialogHeader>

            <div
                data-slot="condition-dialog-body"
                class="min-h-0 flex-1 overflow-y-auto px-6 pb-6"
            >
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

                <p
                    v-else-if="!ready"
                    role="status"
                    class="text-sm text-muted-foreground"
                >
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
                                :disabled="!canPickSegment"
                            />
                            Contacts in a segment{{
                                canPickSegment ? '' : ' (none yet)'
                            }}
                        </label>
                    </fieldset>

                    <div v-if="mode === 'filters'" class="space-y-3">
                        <fieldset
                            v-for="(filter, index) in filters"
                            :id="`condition-filter-${index}`"
                            :key="rowKeys[index]"
                            class="space-y-3 rounded-md border border-border p-4"
                        >
                            <legend
                                class="float-left w-full text-sm font-medium"
                            >
                                Filter {{ index + 1 }}
                            </legend>
                            <div
                                class="clear-both grid gap-3 md:grid-cols-3 md:items-end"
                            >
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
                                        <option
                                            v-for="option in CONNECTOR_OPTIONS"
                                            :key="option.value"
                                            :value="option.value"
                                        >
                                            {{ option.label }}
                                        </option>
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
                                                (
                                                    $event.target as HTMLSelectElement
                                                ).value as ConditionCategory,
                                            )
                                        "
                                    >
                                        <option
                                            v-for="category in CATEGORIES"
                                            :key="category.value"
                                            :value="category.value"
                                            :disabled="
                                                !hasOptions(category.key)
                                            "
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
                                        <option
                                            v-for="option in MODE_OPTIONS"
                                            :key="option.value"
                                            :value="option.value"
                                        >
                                            {{ option.label }}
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
                                @update:filter="
                                    (next) => (filters[index] = next)
                                "
                            />
                            <ValueListFilterEditor
                                v-else
                                :filter="filter"
                                :index="index"
                                :processing="false"
                                :tags="tagOptions"
                                :lists="options?.lists ?? []"
                                :topics="topicOptions"
                                @update:filter="
                                    (next) => (filters[index] = next)
                                "
                            />

                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                :aria-label="`Remove filter ${index + 1}`"
                                @click="removeFilter(index)"
                            >
                                Remove filter
                            </Button>
                        </fieldset>

                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            id="condition-add-filter"
                            :disabled="available.length === 0"
                            @click="addFilter"
                        >
                            Add filter
                        </Button>
                    </div>

                    <div v-else class="grid gap-1">
                        <label
                            class="text-sm font-medium"
                            for="condition-segment"
                            >Segment</label
                        >
                        <select
                            id="condition-segment"
                            v-model.number="segmentId"
                            :class="FIELD_CLASS"
                        >
                            <option :value="0" disabled>
                                Select a segment
                            </option>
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

                    <ConditionEmptyStates
                        v-if="options"
                        :options="options"
                        :show-categories="mode === 'filters'"
                    />
                </div>
            </div>

            <DialogFooter
                class="shrink-0 flex-row flex-wrap items-center justify-end gap-2 border-t border-border bg-background px-6 py-4"
            >
                <p
                    v-if="ready && reason"
                    id="condition-dialog-reason"
                    class="w-full text-sm text-muted-foreground sm:mr-auto sm:w-auto"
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
