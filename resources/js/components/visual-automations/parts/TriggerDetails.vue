<script setup lang="ts">
import { computed, inject } from 'vue';

import LinkNameInput from '@/components/links/LinkNameInput.vue';

import { builderKey } from '../builderContext';
import { useLinkNames } from '../linkTrigger';
import { TRIGGER_HELP, type TriggerType } from '../types';

/**
 * The fields of the trigger types that have no tag, list or sequence: the
 * attribute key of the attribute trigger, the link name of the link trigger,
 * and the help text of the subscribe, resubscribe and API triggers.
 */
const props = defineProps<{
    nodeId: string;
    type: TriggerType;
    attributeKey: string | null;
    linkName?: string | null;
}>();

const builder = inject(builderKey)!;

// A key that no contact has now stays visible as a choice.
const attributeOptions = computed(() => {
    const keys = builder.attributes ?? [];

    return props.attributeKey && !keys.includes(props.attributeKey)
        ? [props.attributeKey, ...keys]
        : keys;
});

const setAttributeKey = (event: Event) => {
    const raw = (event.target as HTMLSelectElement).value;
    builder.updateNodeData(props.nodeId, {
        attribute_key: raw === '' ? null : raw,
    });
};

const linkNames = useLinkNames();

const setLinkName = (value: string) =>
    builder.updateNodeData(props.nodeId, { link_name: value });

const help = computed(() => TRIGGER_HELP[props.type] ?? null);
</script>

<template>
    <div
        v-if="type === 'attribute_changed'"
        class="mt-3 grid min-w-0 gap-2 text-sm"
    >
        <label
            :for="`attribute-${nodeId}`"
            class="text-xs font-medium text-muted-foreground"
        >
            Attribute
        </label>
        <select
            :id="`attribute-${nodeId}`"
            class="nodrag w-full min-w-0 truncate rounded-md border border-border bg-background px-2 py-1.5 text-sm"
            :disabled="!builder.isEditable"
            :value="attributeKey ?? ''"
            @change="setAttributeKey"
        >
            <option value="">Any attribute</option>
            <option v-for="key in attributeOptions" :key="key" :value="key">
                {{ key }}
            </option>
        </select>
        <p
            v-if="!attributeOptions.length"
            class="text-xs text-muted-foreground"
        >
            No contact has a custom attribute yet. The trigger starts when any
            attribute changes.
        </p>
    </div>

    <div
        v-else-if="type === 'link_clicked'"
        class="mt-3 grid min-w-0 gap-2 text-sm"
    >
        <label
            :for="`trigger-link-name-${nodeId}`"
            class="text-xs font-medium text-muted-foreground"
        >
            Link name
        </label>
        <LinkNameInput
            :id="`trigger-link-name-${nodeId}`"
            :model-value="linkName ?? ''"
            :link-names="linkNames"
            :disabled="!builder.isEditable"
            hint="Name a link in the link settings of the email editor."
            class="nodrag w-full min-w-0 rounded-md border border-border bg-background px-2 py-1.5 text-sm"
            @update:model-value="setLinkName"
        />
    </div>

    <div v-else-if="help" class="mt-3 grid min-w-0 gap-2 text-xs">
        <p class="text-muted-foreground">{{ help }}</p>
        <template v-if="type === 'api'">
            <code
                v-if="builder.apiTriggerUrl"
                class="nodrag block rounded-[var(--bm-radius-sm)] border px-2 py-1.5 font-[family-name:var(--bm-font-mono)] break-all select-all"
                style="
                    color: var(--bm-text-2);
                    background-color: var(--bm-surface-2);
                    border-color: var(--bm-border);
                "
            >
                POST {{ builder.apiTriggerUrl }}
            </code>
            <p v-else class="text-muted-foreground">
                Save the automation to see the URL.
            </p>
        </template>
    </div>
</template>
