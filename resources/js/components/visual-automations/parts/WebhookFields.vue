<script setup lang="ts">
import { computed, inject, ref } from 'vue';

import { MAX_URL_LENGTH } from '../actionSettings';
import { builderKey } from '../builderContext';

const props = defineProps<{
    nodeId: string;
    url: string | null | undefined;
}>();

const emit = defineEmits<{ change: [url: string] }>();

const builder = inject(builderKey)!;

const secret = computed(() => builder.webhookSecret ?? null);
const copied = ref(false);

const setUrl = (event: Event) =>
    emit('change', (event.target as HTMLInputElement).value.trim());

const copySecret = async () => {
    if (!secret.value) {
        return;
    }

    await navigator.clipboard.writeText(secret.value);
    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
};
</script>

<template>
    <div class="mt-3 grid min-w-0 gap-2 text-sm">
        <label
            :for="`webhook-url-${nodeId}`"
            class="text-xs font-medium text-muted-foreground"
        >
            URL
        </label>
        <input
            :id="`webhook-url-${nodeId}`"
            type="url"
            inputmode="url"
            autocomplete="off"
            spellcheck="false"
            placeholder="https://example.com/hooks"
            :maxlength="MAX_URL_LENGTH"
            :disabled="!builder.isEditable"
            :aria-describedby="`webhook-help-${nodeId}`"
            class="nodrag w-full min-w-0 rounded-md border border-border bg-background px-2 py-1.5 font-[family-name:var(--bm-font-mono)] text-xs"
            :value="props.url ?? ''"
            @change="setUrl"
        />
        <p :id="`webhook-help-${nodeId}`" class="text-xs text-muted-foreground">
            Sends a POST with the contact as JSON. The header
            <code class="font-[family-name:var(--bm-font-mono)]"
                >X-Byomailer-Signature</code
            >
            signs it.
        </p>
        <button
            v-if="secret"
            type="button"
            class="nodrag justify-self-start text-xs font-medium text-primary underline-offset-2 hover:underline"
            @click="copySecret"
        >
            {{ copied ? 'Copied' : 'Copy signing secret' }}
        </button>
        <p v-else class="text-xs text-muted-foreground">
            Save the automation to get the signing secret.
        </p>
    </div>
</template>
