<script setup lang="ts">
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import type { useLeaveGuard } from '@/composables/useLeaveGuard';

defineProps<{
    guard: ReturnType<typeof useLeaveGuard>;
}>();
</script>

<template>
    <ConfirmDialog
        :is-open="guard.isAsking.value"
        title="Leave without saving?"
        description="This step has changes that are not saved. If you leave, you lose them."
        confirm-label="Leave"
        cancel-label="Stay"
        @update:is-open="(open?: boolean) => !open && guard.stay()"
        @confirm="guard.leave"
    />
</template>
