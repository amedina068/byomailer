<script setup lang="ts">
import { PhFunnel } from '@phosphor-icons/vue';
import { findParentNode, type Editor } from '@tiptap/core';
import {
    computed,
    defineAsyncComponent,
    onBeforeUnmount,
    ref,
    useId,
    watch,
} from 'vue';

import type { ConditionValue, StoredCondition } from '@/lib/conditionFilters';

const ConditionDialog = defineAsyncComponent(
    () => import('./ConditionDialog.vue'),
);

const props = defineProps<{
    editor: Editor;
    disabled: boolean;
}>();

const isOpen = ref(false);
/** The dialog loads on the first open only. */
const hasOpened = ref(false);
const initial = ref<StoredCondition | null>(null);
/** The section that asked for an edit, or null to wrap the selection. */
const editPos = ref<number | null>(null);

const reasonId = useId();
/** The reason of the last blocked click, shown until the button can act. */
const notice = ref('');

/** With an empty selection inside a section, a click edits that section. */
const sectionAtCursor = computed(() =>
    props.editor.state.selection.empty
        ? findParentNode((node) => node.type.name === 'conditionalSection')(
              props.editor.state.selection,
          )
        : undefined,
);

const blockedReason = computed(() =>
    sectionAtCursor.value || props.editor.can().setConditionalSection([])
        ? null
        : 'This part of the email cannot be limited. Select whole paragraphs, or move the cursor out of the list.',
);

watch(blockedReason, (reason) => {
    if (reason === null) {
        notice.value = '';
    }
});

const title = computed(() => {
    if (blockedReason.value) {
        return blockedReason.value;
    }

    if (sectionAtCursor.value) {
        return 'Edit who sees the section at the cursor.';
    }

    return props.editor.state.selection.empty
        ? 'Show the block at the cursor only to some contacts.'
        : 'Show the selected blocks only to some contacts.';
});

const open = (pos: number | null, value: StoredCondition | null): void => {
    editPos.value = pos;
    initial.value = value;
    hasOpened.value = true;
    isOpen.value = true;
};

const onClick = (event: MouseEvent): void => {
    if (blockedReason.value !== null) {
        notice.value = blockedReason.value;

        return;
    }

    // Some browsers do not focus a clicked button. The dialog returns the focus to it.
    (event.currentTarget as HTMLButtonElement).focus();

    const section = sectionAtCursor.value;

    open(section?.pos ?? null, section?.node.attrs.condition ?? null);
};

// The section headers ask this button to open the dialog for their condition.
const storage = props.editor.storage.conditionalSection;

storage.onEditRequest = (pos) =>
    open(pos, props.editor.state.doc.nodeAt(pos)?.attrs.condition ?? null);

onBeforeUnmount(() => {
    storage.onEditRequest = () => {};
});

const apply = (value: ConditionValue): void => {
    if (editPos.value === null) {
        props.editor.commands.setConditionalSection(value);
    } else {
        props.editor.commands.updateConditionalSection(editPos.value, value);
    }
};
</script>

<template>
    <button
        type="button"
        class="inline-flex touch-target items-center gap-1 rounded px-1.5 py-1 text-xs whitespace-nowrap transition hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none aria-disabled:opacity-50 aria-pressed:bg-muted"
        :aria-pressed="sectionAtCursor !== undefined"
        :aria-disabled="blockedReason !== null"
        :aria-describedby="blockedReason ? reasonId : undefined"
        :disabled="disabled"
        :title="title"
        @click="onClick"
    >
        <PhFunnel weight="regular" class="h-4 w-4" aria-hidden="true" />
        Show only to…
    </button>
    <span v-if="blockedReason" :id="reasonId" class="sr-only">{{
        blockedReason
    }}</span>
    <span role="status" class="text-xs text-[var(--bm-text-2)]">{{
        notice
    }}</span>

    <ConditionDialog
        v-if="hasOpened"
        v-model:open="isOpen"
        :initial="initial"
        @apply="apply"
    />
</template>
