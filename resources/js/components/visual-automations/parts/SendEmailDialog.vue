<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

import InputError from '@/components/InputError.vue';
import TemplatePickerModal from '@/components/templates/TemplatePickerModal.vue';
import TiptapEditor from '@/components/TiptapEditor.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogScrollContent,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTemplateApply } from '@/composables/useTemplateApply';
import { extractSlot, hydrateTemplate } from '@/lib/template-slot';
import emailRoutes from '@/routes/visual-automations/emails';

import type { AutomationEmail, EmailIdentityOption } from '../types';

const props = defineProps<{
    automationId: number;
    nodeId: string;
    email: AutomationEmail | null;
    identities: EmailIdentityOption[];
    /** A live automation shows the email, but the user cannot change it. */
    editable: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{ saved: [emailId: number] }>();

const UNSUBSCRIBE_VARIABLE = '{{ unsubscribe_url }}';

const isTemplatePickerOpen = ref(false);
const isSendingTest = ref(false);

const form = useForm({
    subject: '',
    preview_text: '',
    content: '',
    email_identity_id: '',
    email_template_id: null as number | null,
});

const { appliedTemplate, removeTemplate, handleTemplateSelect } =
    useTemplateApply(form);

// The editor edits the content slot. With a template, the stored slot is
// the content. With no template, the slot of the stored HTML is the content.
const fillForm = (email: AutomationEmail | null): void => {
    const html = email?.html_content ?? '';

    form.subject = email?.subject ?? '';
    form.preview_text = email?.preview_text ?? '';
    form.email_template_id = email?.email_template
        ? email.email_template_id
        : null;
    appliedTemplate.value = email?.email_template ?? null;
    form.content = appliedTemplate.value
        ? (email?.template_slot_content ??
          extractSlot(html).slotContent ??
          html)
        : extractSlot(html).slotContent || html;
    form.email_identity_id = email?.email_identity_id
        ? String(email.email_identity_id)
        : props.identities[0]
          ? String(props.identities[0].id)
          : '';
    form.clearErrors();
};

watch(open, (isOpen) => isOpen && fillForm(props.email), { immediate: true });

const hasIdentities = computed(() => props.identities.length > 0);

// The server refuses a change of a live automation with an `email` error.
const liveError = computed(
    () => (form.errors as Record<string, string | undefined>).email,
);

const save = (): void => {
    form.transform((data) => ({
        ...data,
        email_identity_id:
            data.email_identity_id === ''
                ? null
                : Number(data.email_identity_id),
        content: appliedTemplate.value
            ? hydrateTemplate(appliedTemplate.value.html_content, data.content)
            : data.content,
    })).put(emailRoutes.update([props.automationId, props.nodeId]).url, {
        preserveState: true,
        preserveScroll: true,
        onSuccess: (page) => {
            const emails = page.props.emails as
                Record<string, AutomationEmail> | undefined;
            const saved = emails?.[props.nodeId];

            if (saved) {
                emit('saved', saved.id);
            }

            open.value = false;
        },
    });
};

const sendTest = (): void => {
    isSendingTest.value = true;

    router.post(
        emailRoutes.testMail([props.automationId, props.nodeId]).url,
        {},
        {
            preserveState: true,
            preserveScroll: true,
            onFinish: () => (isSendingTest.value = false),
        },
    );
};
</script>

<template>
    <Dialog v-model:open="open">
        <DialogScrollContent class="sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle>Email of this step</DialogTitle>
                <DialogDescription>
                    Each contact that reaches this step gets this email one
                    time. Put the {{ UNSUBSCRIBE_VARIABLE }} variable in a link.
                </DialogDescription>
            </DialogHeader>

            <form class="grid gap-4" @submit.prevent="save">
                <div class="grid gap-2">
                    <label
                        :for="`email-subject-${nodeId}`"
                        class="text-sm font-medium"
                    >
                        Subject
                    </label>
                    <input
                        :id="`email-subject-${nodeId}`"
                        v-model="form.subject"
                        type="text"
                        maxlength="255"
                        :disabled="!editable"
                        class="rounded-md border border-border bg-background px-3 py-2 text-sm disabled:opacity-60"
                        placeholder="Welcome, {{ name }}"
                    />
                    <InputError :message="form.errors.subject" />
                </div>

                <div class="grid gap-2">
                    <label
                        :for="`email-preview-${nodeId}`"
                        class="text-sm font-medium"
                    >
                        Preview text
                    </label>
                    <input
                        :id="`email-preview-${nodeId}`"
                        v-model="form.preview_text"
                        type="text"
                        maxlength="255"
                        :disabled="!editable"
                        class="rounded-md border border-border bg-background px-3 py-2 text-sm disabled:opacity-60"
                    />
                    <InputError :message="form.errors.preview_text" />
                </div>

                <div class="grid gap-2">
                    <label
                        :for="`email-sender-${nodeId}`"
                        class="text-sm font-medium"
                    >
                        Send from
                    </label>
                    <select
                        :id="`email-sender-${nodeId}`"
                        v-model="form.email_identity_id"
                        :disabled="!editable || !hasIdentities"
                        class="rounded-md border border-border bg-background px-3 py-2 text-sm disabled:opacity-60"
                    >
                        <option value="" disabled>Select a sender</option>
                        <option
                            v-for="identity in identities"
                            :key="identity.id"
                            :value="String(identity.id)"
                        >
                            {{ identity.name ?? identity.email }} &lt;{{
                                identity.email
                            }}&gt;{{
                                identity.identity_status &&
                                identity.identity_status !== 'verified'
                                    ? ' (not verified)'
                                    : ''
                            }}
                        </option>
                    </select>
                    <InputError :message="form.errors.email_identity_id" />
                    <p
                        v-if="!hasIdentities"
                        class="text-xs text-muted-foreground"
                    >
                        Add an email identity in Settings before you send.
                    </p>
                </div>

                <div class="grid gap-2">
                    <div class="flex items-center justify-between">
                        <span class="text-sm font-medium">Content</span>
                        <button
                            v-if="editable"
                            type="button"
                            class="text-xs font-medium text-primary hover:underline"
                            @click="isTemplatePickerOpen = true"
                        >
                            {{
                                appliedTemplate
                                    ? 'Change template'
                                    : 'Use template'
                            }}
                        </button>
                    </div>
                    <div
                        v-if="appliedTemplate"
                        class="flex items-center justify-between rounded-[var(--bm-radius-md)] border border-primary/40 bg-primary/5 px-3 py-2 text-xs"
                    >
                        <span class="font-mono text-foreground">
                            Template:
                            <strong>{{ appliedTemplate.name }}</strong>
                        </span>
                        <button
                            v-if="editable"
                            type="button"
                            class="font-medium text-destructive hover:underline"
                            @click="removeTemplate"
                        >
                            Remove template
                        </button>
                    </div>
                    <TiptapEditor
                        v-model="form.content"
                        :template="appliedTemplate"
                        aria-label="Content of the email"
                        placeholder="Write the email..."
                        :disabled="!editable || form.processing"
                    />
                    <InputError :message="form.errors.content" />
                </div>

                <InputError :message="liveError" />

                <DialogFooter class="gap-2 sm:justify-between">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="!email || isSendingTest || form.processing"
                        :title="email ? undefined : 'Save the email first.'"
                        @click="sendTest"
                    >
                        {{ isSendingTest ? 'Sending...' : 'Send test email' }}
                    </Button>
                    <div class="flex gap-2">
                        <Button
                            type="button"
                            variant="ghost"
                            @click="open = false"
                        >
                            {{ editable ? 'Cancel' : 'Close' }}
                        </Button>
                        <Button
                            v-if="editable"
                            type="submit"
                            :disabled="form.processing"
                        >
                            {{ form.processing ? 'Saving...' : 'Save email' }}
                        </Button>
                    </div>
                </DialogFooter>
            </form>

            <TemplatePickerModal
                :is-open="isTemplatePickerOpen"
                @update:is-open="
                    (value: boolean) => (isTemplatePickerOpen = value)
                "
                @select="handleTemplateSelect"
            />
        </DialogScrollContent>
    </Dialog>
</template>
