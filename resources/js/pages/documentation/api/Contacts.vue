<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

import EndpointCard from '@/components/documentation/EndpointCard.vue';
import { useDocumentationSidebar } from '@/composables/useDocumentationSidebar';
import DocumentationLayout from '@/layouts/documentation/DocumentationLayout.vue';

import { endpoints } from './contacts/endpoints';

const { activeSection, sidebarItems } = useDocumentationSidebar('api-contacts');
</script>

<template>
    <Head title="Contacts API: Add, Update, and Unsubscribe Contacts">
        <meta
            head-key="description"
            name="description"
            content="BYOMailer Contacts API reference. List and read contacts, add a contact to a list, update a contact, unsubscribe a contact, and remove a contact from a list."
        />
    </Head>

    <DocumentationLayout
        :active-section="activeSection"
        :sidebar-items="sidebarItems"
    >
        <div class="mb-8">
            <h1 class="text-4xl font-bold tracking-tight">Contacts</h1>
            <p class="mt-4 text-lg text-muted-foreground">
                Manage your email contacts within lists.
            </p>
        </div>

        <div class="space-y-10">
            <EndpointCard
                v-for="(endpoint, index) in endpoints"
                :key="index"
                :endpoint="endpoint"
                :id="`contacts-${index}`"
            />
        </div>
    </DocumentationLayout>
</template>
