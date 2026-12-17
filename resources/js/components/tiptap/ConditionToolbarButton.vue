<script setup lang="ts">
import { PhFunnel } from '@phosphor-icons/vue';
import type { Editor } from '@tiptap/core';
import { computed, defineAsyncComponent, onBeforeUnmount, ref } from 'vue';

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

const blockedReason = computed(() =>
    props.editor.can().setConditionalSection([])
        ? null
        : 'No block here can take a section. Select whole blocks, or move the cursor out of the list.',
);

const title = computed(
    () =>
        blockedReason.value ??
        (props.editor.state.selection.empty
            ? 'Show the block at the cursor only to some contacts.'
            : 'Show the selected blocks only to some contacts.'),
);

const open = (pos: number | null, value: StoredCondition | null): void => {
    editPos.value = pos;
    initial.value = value;
    hasOpened.value = true;
    isOpen.value = true;
};

const openForSelection = (event: MouseEvent): void => {
    if (blockedReason.value !== null) {
        return;
    }

    // Some browsers do not focus a clicked button. The dialog returns the focus to it.
    (event.currentTarget as HTMLButtonElement).focus();
    open(null, null);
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
        class="inline-flex items-center gap-1 rounded px-1.5 py-1 text-xs transition hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none aria-disabled:opacity-50 aria-pressed:bg-muted"
        :aria-pressed="editor.isActive('conditionalSection')"
        :aria-disabled="blockedReason !== null"
        :disabled="disabled"
        :title="title"
        @click="openForSelection"
    >
        <PhFunnel weight="regular" class="h-4 w-4" aria-hidden="true" />
        Show only to…
    </button>

    <ConditionDialog
        v-if="hasOpened"
        v-model:open="isOpen"
        :initial="initial"
        @apply="apply"
    />
</template>
