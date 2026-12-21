<script setup lang="ts">
import { PhFunnel } from '@phosphor-icons/vue';
import { NodeViewContent, NodeViewWrapper, nodeViewProps } from '@tiptap/vue-3';
import { computed, onMounted } from 'vue';

import { useConditionOptions } from '@/composables/useConditionOptions';
import type { ConditionOptions, StoredCondition } from '@/lib/conditionFilters';
import { conditionSentence } from '@/lib/conditionSentence';
import { conditionMatchesNobody } from '@/lib/conditionState';

const props = defineProps(nodeViewProps);

const { options, load } = useConditionOptions();

onMounted(() => {
    void load();
});

/*
 * Until the options load, every list counts as truncated, so no reference
 * shows as deleted and no false warning shows. Each list, topic and segment
 * of the condition reads "…" in place of its id.
 */
const notLoaded = (value: StoredCondition): ConditionOptions => {
    const ids = (category: 'lists' | 'topics'): number[] =>
        Array.isArray(value)
            ? value.flatMap((filter) =>
                  filter.category === category ? filter.values : [],
              )
            : [];
    const segment =
        typeof value === 'object' && !Array.isArray(value)
            ? [{ id: value.segment_id, name: '…', archived: false }]
            : [];

    return {
        tags: [],
        lists: ids('lists').map((id) => ({ id, name: '…' })),
        topics: ids('topics').map((id) => ({ id, name: '…', list_name: null })),
        attribute_keys: [],
        segments: segment,
        truncated: {
            tags: true,
            lists: true,
            topics: true,
            attribute_keys: true,
            segments: true,
        },
    };
};

const NOBODY = 'Nobody sees this section now.';
const INVALID_NEXT_STEP = 'Edit or remove it.';
const FLAG = /^\((deleted|archived)\)$/;

const condition = computed(() => props.node.attrs.condition as StoredCondition);
const isInvalid = computed(() => typeof condition.value === 'string');
const sentence = computed(() =>
    conditionSentence(
        condition.value,
        options.value ?? notLoaded(condition.value),
    ),
);
const matchesNobody = computed(
    () =>
        options.value !== null &&
        conditionMatchesNobody(condition.value, options.value),
);

/** The sentence in parts, so each "(deleted)" and "(archived)" gets the warning colour. */
const parts = computed(() =>
    sentence.value
        .split(/(\((?:deleted|archived)\))/)
        .filter((text) => text !== '')
        .map((text) => ({ text, flagged: FLAG.test(text) })),
);

const groupName = computed(() => {
    const name = isInvalid.value
        ? `Conditional section: invalid condition. ${INVALID_NEXT_STEP}`
        : `Conditional section: shown only if ${sentence.value}`;

    return matchesNobody.value ? `${name}. ${NOBODY}` : name;
});

const edit = (event: MouseEvent): void => {
    const pos = props.getPos();

    // Some browsers do not focus a clicked button. The dialog returns the focus to it.
    (event.currentTarget as HTMLButtonElement).focus();

    if (pos !== undefined) {
        props.editor.storage.conditionalSection.onEditRequest(pos);
    }
};

const remove = (): void => {
    const pos = props.getPos();

    if (pos !== undefined) {
        props.editor.chain().focus().unsetConditionalSection(pos).run();
    }
};

/*
 * Each target is at least 24 px high, and 44 px on a touch screen. A button
 * is never wider than the section header. If the label does not fit on one
 * line, it wraps, so the button keeps the padding of the section box.
 */
const BUTTON =
    'inline-flex min-h-6 max-w-full items-center rounded-[var(--bm-radius-md)] px-2 py-0.5 text-left text-xs text-[var(--bm-text-2)] transition hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none pointer-coarse:min-h-11';
</script>

<template>
    <NodeViewWrapper
        role="group"
        :aria-label="groupName"
        class="my-2 rounded-[var(--bm-radius-md)] border border-dashed border-[var(--bm-border)] px-3 py-2"
    >
        <!--
            The section width sets the layout, so a nested section stacks
            the sentence above the buttons.
        -->
        <div
            contenteditable="false"
            class="@container mb-1 text-xs text-[var(--bm-text-3)] select-none"
        >
            <div
                class="flex flex-col gap-1 @lg:flex-row @lg:items-center @lg:gap-2"
            >
                <div
                    class="flex min-w-0 flex-1 flex-wrap items-center gap-x-2 gap-y-1"
                >
                    <PhFunnel
                        weight="regular"
                        class="h-3.5 w-3.5 shrink-0"
                        aria-hidden="true"
                    />
                    <span>
                        <template v-if="!isInvalid">Shown only if: </template>
                        <span
                            v-for="(part, index) in parts"
                            :key="index"
                            :class="
                                part.flagged || isInvalid
                                    ? 'font-medium text-[var(--bm-warning)]'
                                    : undefined
                            "
                            >{{ part.text }}</span
                        >
                    </span>
                    <span v-if="isInvalid">{{ INVALID_NEXT_STEP }}</span>
                    <span
                        v-if="matchesNobody"
                        class="font-medium text-[var(--bm-warning)]"
                        >{{ NOBODY }}</span
                    >
                </div>
                <span class="flex shrink-0 flex-wrap gap-2">
                    <button
                        type="button"
                        :class="BUTTON"
                        :aria-label="`Edit who sees this: ${sentence}`"
                        @click="edit"
                    >
                        Edit who sees this
                    </button>
                    <button
                        type="button"
                        :class="BUTTON"
                        :aria-label="`Remove (show to everyone): ${sentence}`"
                        title="Show this text to everyone. Your text stays."
                        @click="remove"
                    >
                        Remove (show to everyone)
                    </button>
                </span>
            </div>
        </div>
        <NodeViewContent />
    </NodeViewWrapper>
</template>
