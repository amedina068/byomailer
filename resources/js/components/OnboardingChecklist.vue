<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    PhCaretDown,
    PhCheck,
    PhClipboardText,
    PhEyeSlash,
} from '@phosphor-icons/vue';
import { computed, ref } from 'vue';

import { Button } from '@/components/ui/button';
import Progress from '@/components/ui/progress/Progress.vue';
import { useCanWrite } from '@/composables/useCanWrite';
import { useIsAdmin } from '@/composables/useIsAdmin';
import { useOnboardingChecklist } from '@/composables/useOnboardingChecklist';
import type { OnboardingChecklistStep } from '@/types';

const { checklist, isVisible, hideGuide } = useOnboardingChecklist();
const isOpen = ref(false);
const isHiding = ref(false);
const isAdmin = useIsAdmin();
const canWrite = useCanWrite();

/** The dashboard card counts "SES steps". This guide counts "setup tasks". */
const countLabel = computed(() =>
    checklist.value
        ? `${checklist.value.completed} of ${checklist.value.total} setup tasks done`
        : '',
);

/** The people that a member must ask, or null when the member can do the step. */
function whoToAsk(step: OnboardingChecklistStep): string | null {
    if (step.adminOnly && !isAdmin.value) {
        return 'an admin';
    }

    return step.method === 'post' && !canWrite.value
        ? 'an admin or an editor'
        : null;
}

function toggle(): void {
    isOpen.value = !isOpen.value;
}

function hide(): void {
    isHiding.value = true;
    hideGuide({
        onFinish: () => {
            isHiding.value = false;
        },
    });
}
</script>

<template>
    <div
        v-if="checklist && isVisible"
        class="fixed right-4 bottom-4 z-50 sm:right-6 sm:bottom-6"
    >
        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="translate-y-2 scale-95 opacity-0"
            enter-to-class="translate-y-0 scale-100 opacity-100"
            leave-active-class="transition duration-150 ease-in"
            leave-from-class="translate-y-0 scale-100 opacity-100"
            leave-to-class="translate-y-2 scale-95 opacity-0"
        >
            <div
                v-if="isOpen"
                id="onboarding-checklist-panel"
                role="region"
                aria-labelledby="onboarding-checklist-title"
                class="absolute right-0 bottom-14 w-80 max-w-[calc(100vw-2rem)] overflow-hidden rounded-xl border border-border bg-card shadow-lg"
            >
                <div
                    class="flex items-center justify-between border-b border-border bg-muted/50 px-4 py-3"
                >
                    <div>
                        <h2
                            id="onboarding-checklist-title"
                            class="text-sm font-semibold text-foreground"
                        >
                            Setup guide
                        </h2>
                        <p class="text-xs text-muted-foreground">
                            <span class="font-mono">{{
                                checklist.completed
                            }}</span>
                            of
                            <span class="font-mono">{{ checklist.total }}</span>
                            setup tasks done
                        </p>
                    </div>
                    <button
                        type="button"
                        aria-label="Close setup guide"
                        class="rounded-md p-1 text-muted-foreground transition-colors hover:bg-accent hover:text-foreground"
                        @click="toggle"
                    >
                        <PhCaretDown :size="16" />
                    </button>
                </div>

                <div class="px-4 pt-3 pb-1">
                    <Progress
                        aria-label="Completed steps"
                        :value="checklist.completed"
                        :max="checklist.total"
                        class="h-1.5"
                    />
                </div>

                <div class="p-2">
                    <div
                        v-for="(step, index) in checklist.steps"
                        :key="step.key"
                        :data-step="step.key"
                        class="group relative"
                    >
                        <div
                            v-if="step.completed"
                            class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm"
                        >
                            <span
                                class="flex size-5 shrink-0 items-center justify-center rounded-full bg-primary"
                            >
                                <PhCheck
                                    :size="12"
                                    class="text-primary-foreground"
                                />
                            </span>
                            <span class="text-muted-foreground line-through">
                                {{ step.label }}
                            </span>
                        </div>

                        <div
                            v-else-if="whoToAsk(step)"
                            class="flex items-start gap-3 rounded-lg px-3 py-2.5 text-sm"
                        >
                            <span
                                class="flex size-5 shrink-0 items-center justify-center rounded-full border-2 border-border font-mono text-xs font-medium text-muted-foreground"
                            >
                                {{ index + 1 }}
                            </span>
                            <span class="flex flex-col">
                                <span class="font-medium text-foreground">
                                    {{ step.label }}
                                </span>
                                <span class="text-xs text-muted-foreground">
                                    Ask {{ whoToAsk(step) }} of the account to
                                    do this step.
                                </span>
                            </span>
                        </div>

                        <Link
                            v-else
                            :href="step.href"
                            :method="step.method"
                            :as="step.method === 'post' ? 'button' : 'a'"
                            class="flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-sm transition-colors hover:bg-accent"
                        >
                            <span
                                class="flex size-5 shrink-0 items-center justify-center rounded-full border-2 border-primary text-xs font-medium text-primary"
                            >
                                {{ index + 1 }}
                            </span>
                            <span class="font-medium text-foreground">
                                {{ step.label }}
                            </span>
                        </Link>
                    </div>
                </div>

                <div class="flex justify-end border-t border-border px-2 py-2">
                    <Button
                        variant="ghost"
                        size="sm"
                        class="text-muted-foreground"
                        data-test="setup-guide-hide"
                        :disabled="isHiding"
                        @click="hide"
                    >
                        <PhEyeSlash :size="16" />
                        Hide guide
                    </Button>
                </div>
            </div>
        </Transition>

        <Button
            size="default"
            class="gap-2 rounded-full shadow-lg"
            aria-controls="onboarding-checklist-panel"
            :aria-expanded="isOpen"
            @click="toggle"
        >
            <PhClipboardText :size="16" />
            <span data-test="setup-guide-label" class="sr-only sm:not-sr-only"
                >Setup guide</span
            >
            <span
                aria-hidden="true"
                class="flex h-5 min-w-5 items-center justify-center rounded-full bg-primary-foreground px-1.5 font-mono text-xs font-bold text-primary"
            >
                {{ checklist.completed }}/{{ checklist.total }}
            </span>
            <span data-test="setup-guide-count" class="sr-only">{{
                countLabel
            }}</span>
        </Button>
    </div>
</template>
