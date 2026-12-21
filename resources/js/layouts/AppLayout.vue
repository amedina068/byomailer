<script setup lang="ts">
import AppToaster from '@/components/AppToaster.vue';
import OnboardingChecklist from '@/components/OnboardingChecklist.vue';
import { useOnboardingChecklist } from '@/composables/useOnboardingChecklist';
import AppLayout from '@/layouts/app/AppSidebarLayout.vue';
import type { BreadcrumbItemType } from '@/types';

interface Props {
    breadcrumbs?: BreadcrumbItemType[];
}

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});

/** The setup guide floats over the bottom right corner. Keep space for it. */
const { isVisible: setupGuideVisible } = useOnboardingChecklist();
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <div
            data-test="app-layout-content"
            class="p-6"
            :class="{ 'pb-24': setupGuideVisible }"
        >
            <slot />
        </div>
    </AppLayout>
    <AppToaster />
    <OnboardingChecklist />
</template>
