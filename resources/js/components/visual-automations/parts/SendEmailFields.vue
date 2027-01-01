<script setup lang="ts">
import { PhEnvelopeSimple } from '@phosphor-icons/vue';
import { computed, inject, ref } from 'vue';

import { Button } from '@/components/ui/button';

import { builderKey } from '../builderContext';
import {
    EMAIL_STAT_LABELS,
    EMPTY_EMAIL_STATS,
    emailProblems,
    senderLabel,
} from '../emailNode';

import SendEmailDialog from './SendEmailDialog.vue';

const props = defineProps<{
    nodeId: string;
    value: number | null | undefined;
}>();

const builder = inject(builderKey)!;

const isOpen = ref(false);

const automationId = computed(() => builder.emailNodes?.automationId ?? null);

// A saved email of the node. The workflow can be unsaved, so the node can
// have no value yet.
const storedEmail = computed(
    () => builder.emailNodes?.emails[props.nodeId] ?? null,
);

// The card shows the email only when the node points to it.
const email = computed(() =>
    storedEmail.value?.id === props.value ? storedEmail.value : null,
);

const stats = computed(() => email.value?.stats ?? EMPTY_EMAIL_STATS);
const problems = computed(() => emailProblems(email.value));
const sender = computed(() => senderLabel(email.value));

const onSaved = (emailId: number): void => {
    if (emailId !== props.value) {
        builder.updateNodeData(props.nodeId, { value: emailId });
    }
};
</script>

<template>
    <div class="mt-3 grid min-w-0 gap-2 text-sm">
        <p
            v-if="automationId === null"
            class="rounded-md border border-dashed border-border px-2 py-1.5 text-xs text-muted-foreground"
        >
            Save the automation, then write the email of this step.
        </p>
        <template v-else>
            <div
                class="grid min-w-0 gap-0.5 rounded-md border border-border px-2 py-1.5"
            >
                <p class="flex min-w-0 items-center gap-1.5 font-medium">
                    <PhEnvelopeSimple :size="14" class="shrink-0" />
                    <span class="truncate" :title="email?.subject ?? undefined">
                        {{ email?.subject || 'No subject yet' }}
                    </span>
                </p>
                <p
                    class="truncate text-xs text-muted-foreground"
                    :title="sender ?? undefined"
                >
                    {{ sender ?? 'No sender yet' }}
                </p>
            </div>

            <dl
                v-if="email"
                class="grid grid-cols-3 gap-x-2 gap-y-1 text-xs"
                aria-label="Numbers of this email"
            >
                <div
                    v-for="item in EMAIL_STAT_LABELS"
                    :key="item.key"
                    class="min-w-0"
                >
                    <dt class="truncate text-muted-foreground">
                        {{ item.label }}
                    </dt>
                    <dd class="font-mono text-foreground">
                        {{ stats[item.key].toLocaleString() }}
                    </dd>
                </div>
            </dl>

            <ul
                v-if="problems.length"
                class="grid gap-0.5 text-xs text-(--bm-warning)"
            >
                <li v-for="problem in problems" :key="problem">
                    {{ problem }}
                </li>
            </ul>

            <Button
                type="button"
                variant="outline"
                size="sm"
                class="nodrag"
                @click="isOpen = true"
            >
                {{
                    !builder.isEditable
                        ? 'View email'
                        : email
                          ? 'Edit email'
                          : 'Write email'
                }}
            </Button>

            <SendEmailDialog
                v-model:open="isOpen"
                :automation-id="automationId"
                :node-id="nodeId"
                :email="storedEmail"
                :identities="builder.emailNodes?.identities ?? []"
                :editable="builder.isEditable"
                @saved="onSaved"
            />
        </template>
    </div>
</template>
