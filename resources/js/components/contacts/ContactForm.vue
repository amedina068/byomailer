<script setup lang="ts">
import { Form } from '@inertiajs/vue3';

import ContactController from '@/actions/App/Http/Controllers/ContactController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useAccessLevel } from '@/composables/useAccessLevel';
import { fieldErrorAttrs } from '@/lib/fieldErrors';

const storeRoute = ContactController.store();
const { isReadOnly } = useAccessLevel();
</script>

<template>
    <Form
        :action="storeRoute.url"
        :method="storeRoute.method"
        class="space-y-6"
        novalidate
        v-slot="{ errors, processing }"
    >
        <div class="grid gap-2">
            <Label for="email" required class="text-foreground">
                Email address
            </Label>
            <input
                id="email"
                name="email"
                type="email"
                placeholder="subscriber@example.com"
                required
                v-bind="fieldErrorAttrs('email', errors.email)"
                class="rounded-lg border border-border bg-background px-3 py-2 text-sm text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none aria-invalid:border-destructive"
            />
            <InputError field="email" :message="errors.email" />
        </div>

        <div class="grid gap-2">
            <Label for="name" class="text-foreground">
                Name
                <span class="text-muted-foreground">(optional)</span>
            </Label>
            <input
                id="name"
                name="name"
                type="text"
                placeholder="John Doe"
                v-bind="fieldErrorAttrs('name', errors.name)"
                class="rounded-lg border border-border bg-background px-3 py-2 text-sm text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none aria-invalid:border-destructive"
            />
            <InputError field="name" :message="errors.name" />
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <Button type="submit" :disabled="processing || isReadOnly">
                <Spinner v-if="processing" class="mr-2" />
                Create contact
            </Button>
        </div>
    </Form>
</template>
