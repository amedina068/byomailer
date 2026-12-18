<script setup lang="ts">
import { PhEye } from '@phosphor-icons/vue';

import {
    useAccessLevel,
    VIEW_ONLY_MESSAGE,
} from '@/composables/useAccessLevel';

const { isReadOnly } = useAccessLevel();
</script>

<template>
    <div
        v-if="isReadOnly"
        role="status"
        class="flex items-center justify-center gap-2 bg-(--bm-info-light) px-4 py-2 text-xs font-semibold text-(--bm-info)"
    >
        <PhEye :size="14" class="shrink-0" />
        {{ VIEW_ONLY_MESSAGE }}
    </div>
</template>
