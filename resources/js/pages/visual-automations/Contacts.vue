<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';

import PaginatedContactsTable from '@/components/contacts/PaginatedContactsTable.vue';
import type {
    ContactRow,
    FilterOption,
    PaginatedContacts,
} from '@/components/contacts/PaginatedContactsTable.vue';
import EmailStepReport, {
    type EmailStepRow,
} from '@/components/visual-automations/EmailStepReport.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import {
    index as automationsIndex,
    show as automationShow,
} from '@/routes/visual-automations';
import automationContacts from '@/routes/visual-automations/contacts';
import type { BreadcrumbItem } from '@/types';

interface Automation {
    id: number;
    name: string;
    enrollments_count: number;
}

interface StatTotals {
    contacts: number;
    completed: number;
    active: number;
    converted: number;
    exited: number;
}

type EnrollmentRow = ContactRow & { enrollment_status?: string | null };

// The Status column shows the enrollment in this automation, not the
// subscription of the contact.
const enrollmentLabel = (row: EnrollmentRow): string =>
    row.enrollment_status === 'completed' ? 'Completed' : 'Active';

const enrollmentBadge = (row: EnrollmentRow) =>
    row.enrollment_status === 'completed'
        ? {
              backgroundColor: 'var(--bm-success-dim)',
              color: 'var(--bm-success)',
          }
        : { backgroundColor: 'var(--bm-info-dim)', color: 'var(--bm-info)' };

const props = defineProps<{
    automation: Automation;
    contacts: PaginatedContacts;
    filter: string;
    stats: StatTotals;
    emails?: EmailStepRow[];
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Visual Automations', href: automationsIndex().url },
    {
        title: props.automation.name,
        href: automationShow(props.automation.id).url,
    },
    {
        title: 'Contacts',
        href: automationContacts.index(props.automation.id).url,
    },
];

const filterOptions: FilterOption[] = [
    {
        key: 'all',
        label: 'All contacts',
        description: 'Everyone who has been enrolled in this automation.',
    },
    {
        key: 'active',
        label: 'Active',
        description: 'Contacts currently progressing through the workflow.',
    },
    {
        key: 'completed',
        label: 'Completed',
        description:
            'Contacts who left the automation: at the end, at a goal or at an exit condition.',
    },
    {
        key: 'converted',
        label: 'Converted',
        description: 'Contacts who met a goal.',
    },
    {
        key: 'exited',
        label: 'Exited',
        description: 'Contacts who met an exit condition.',
    },
];

const filterLink = (filter: string): string => {
    if (filter === 'all') {
        return automationContacts.index(props.automation.id).url;
    }

    return automationContacts.index(props.automation.id, {
        query: { filter },
    }).url;
};

const statCards = computed(() => [
    {
        key: 'contacts',
        label: 'Total enrolled',
        description: 'All contacts',
        value: props.stats.contacts,
        href: filterLink('all'),
    },
    {
        key: 'active',
        label: 'Active',
        description: 'In progress',
        value: props.stats.active,
        href: filterLink('active'),
    },
    {
        key: 'completed',
        label: 'Completed',
        description: 'Left the automation',
        value: props.stats.completed,
        href: filterLink('completed'),
    },
    {
        key: 'converted',
        label: 'Converted',
        description: 'Met a goal',
        value: props.stats.converted,
        href: filterLink('converted'),
    },
    {
        key: 'exited',
        label: 'Exited',
        description: 'Met an exit condition',
        value: props.stats.exited,
        href: filterLink('exited'),
    },
]);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="`${automation.name} · Contacts`" />

        <PaginatedContactsTable
            :contacts="contacts"
            :filter="filter"
            :filter-options="filterOptions"
            :stat-cards="statCards"
            :filter-link="filterLink"
        >
            <template #extra-headers>
                <th
                    class="px-4 py-2.5 text-left text-[10px] font-semibold tracking-widest uppercase"
                    style="color: var(--bm-text-3)"
                >
                    Status
                </th>
            </template>
            <template #extra-columns="{ contact }">
                <td class="px-4 py-3">
                    <span
                        class="inline-flex items-center gap-1.5 rounded-[var(--bm-radius-sm)] px-2 py-0.5 font-[family-name:var(--bm-font-mono)] text-[10px] font-medium"
                        :style="enrollmentBadge(contact as EnrollmentRow)"
                    >
                        <span
                            class="size-1.5 rounded-full"
                            style="background-color: currentColor"
                        ></span>
                        {{ enrollmentLabel(contact as EnrollmentRow) }}
                    </span>
                </td>
            </template>
            <template #after-stats>
                <EmailStepReport :steps="emails ?? []" />
            </template>
            <template #header>
                <div>
                    <p class="text-sm text-muted-foreground">
                        Visual Automation
                    </p>
                    <h1 class="text-2xl font-semibold text-foreground">
                        {{ automation.name }}
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        View all contacts enrolled in this automation.
                    </p>
                </div>
            </template>
        </PaginatedContactsTable>
    </AppLayout>
</template>
