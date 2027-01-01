<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { PhPaperPlaneTilt } from '@phosphor-icons/vue';

import { Button } from '@/components/ui/button';
import { useCanWrite } from '@/composables/useCanWrite';
import { store } from '@/routes/newsletters';

const canWrite = useCanWrite();
</script>

<template>
    <div class="flex flex-col items-center py-8 text-center">
        <div
            class="mb-3 flex h-12 w-12 items-center justify-center"
            style="
                background-color: var(--bm-elevated);
                border-radius: var(--bm-radius);
            "
        >
            <PhPaperPlaneTilt :size="24" style="color: var(--bm-text-3)" />
        </div>
        <p class="mb-4 text-sm" style="color: var(--bm-text-3)">
            No newsletters yet.
            <template v-if="canWrite">
                Create your first campaign to start sending.
            </template>
        </p>
        <Button v-if="canWrite" as-child size="sm">
            <Link :href="store().url" method="post" as="button"
                >Create Newsletter</Link
            >
        </Button>
    </div>
</template>
