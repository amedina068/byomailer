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

// Until the options load, every list counts as truncated, so no reference
// shows as deleted and no false warning shows.
const NOT_LOADED: ConditionOptions = {
    tags: [],
    lists: [],
    topics: [],
    attribute_keys: [],
    segments: [],
    truncated: {
        tags: true,
        lists: true,
        topics: true,
        attribute_keys: true,
        segments: true,
    },
};

const NOBODY = 'Nobody sees this section now.';
const FLAG = /^\((deleted|archived)\)$/;

const condition = computed(() => props.node.attrs.condition as StoredCondition);
const isInvalid = computed(() => typeof condition.value === 'string');
const sentence = computed(() =>
    conditionSentence(condition.value, options.value ?? NOT_LOADED),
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
        ? 'Conditional section: invalid condition'
        : `Conditional section: shown only if ${sentence.value}`;

    return matchesNobody.value ? `${name}. ${NOBODY}` : name;
});

const edit = (): void => {
    const pos = props.getPos();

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

const BUTTON =
    'rounded-[var(--bm-radius-md)] px-2 py-0.5 text-xs text-[var(--bm-text-2)] transition hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';
</script>

<template>
    <NodeViewWrapper
        role="group"
        :aria-label="groupName"
        class="my-2 rounded-[var(--bm-radius-md)] border border-dashed border-[var(--bm-border)] px-3 py-2"
    >
        <div
            contenteditable="false"
            class="mb-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-[var(--bm-text-3)] select-none"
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
            <span
                v-if="matchesNobody"
                class="font-medium text-[var(--bm-warning)]"
                >{{ NOBODY }}</span
            >
            <span class="ml-auto flex gap-1">
                <button type="button" :class="BUTTON" @click="edit">
                    Edit condition
                </button>
                <button type="button" :class="BUTTON" @click="remove">
                    Remove condition
                </button>
            </span>
        </div>
        <NodeViewContent />
    </NodeViewWrapper>
</template>
