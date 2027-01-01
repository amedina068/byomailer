<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

import AutomationForm from '@/components/AutomationForm.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import {
    create as createRoute,
    index as indexRoute,
} from '@/routes/automations';

type SelectOption = { id: number; name: string };

const props = defineProps<{
    lists: SelectOption[];
    tags: SelectOption[];
    sequences: SelectOption[];
    attributes: string[];
    linkNames: string[];
    storeRoute: string;
}>();

const breadcrumbs = [
    { title: 'Automations', href: indexRoute().url },
    { title: 'Create', href: createRoute().url },
];
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs" title="Create automation">
        <Head title="Create automation" />

        <h1 class="sr-only">Create automation</h1>

        <AutomationForm
            :action="props.storeRoute"
            method="post"
            :lists="props.lists"
            :tags="props.tags"
            :sequences="props.sequences"
            :attributes="props.attributes"
            :link-names="props.linkNames"
        />
    </AppLayout>
</template>
