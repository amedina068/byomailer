<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { PhGoogleLogo } from '@phosphor-icons/vue';

import InputError from '@/components/InputError.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import AuthBase from '@/layouts/AuthLayout.vue';
import { register } from '@/routes';
import { redirect as googleRedirect } from '@/routes/google';
import { store } from '@/routes/login';
import { request } from '@/routes/password';

defineProps<{
    status?: string;
    canResetPassword: boolean;
    canRegister?: boolean;
    canUseGoogle?: boolean;
    googleError?: string;
}>();
</script>

<template>
    <AuthBase
        title="Log in to your account"
        description="Enter your email and password below to log in"
    >
        <Head title="Log in" />

        <div class="mx-auto w-full max-w-sm">
            <div
                v-if="status"
                class="mb-4 text-center text-sm font-medium text-green-700 dark:text-green-400"
            >
                {{ status }}
            </div>

            <InputError :message="googleError" class="mb-4 text-center" />

            <Form
                :action="store().url"
                :method="store().method"
                :reset-on-success="['password']"
                v-slot="{ errors, processing }"
                class="flex flex-col gap-6"
            >
                <div class="grid gap-6">
                    <div class="grid gap-2">
                        <Label for="email">Email address</Label>
                        <Input
                            id="email"
                            :error="errors.email"
                            type="email"
                            name="email"
                            required
                            autofocus
                            autocomplete="email"
                            placeholder="email@example.com"
                        />
                        <InputError field="email" :message="errors.email" />
                    </div>

                    <div class="relative grid gap-2">
                        <Label for="password">Password</Label>
                        <Input
                            id="password"
                            :error="errors.password"
                            type="password"
                            name="password"
                            required
                            autocomplete="current-password"
                            placeholder="Password"
                        />
                        <!-- After the field, so that Tab goes from the email address to the password. -->
                        <TextLink
                            v-if="canResetPassword"
                            :href="request()"
                            class="absolute -top-1 right-0 text-sm"
                        >
                            Forgot password?
                        </TextLink>
                        <InputError
                            field="password"
                            :message="errors.password"
                        />
                    </div>

                    <div class="flex items-center justify-between">
                        <Label
                            for="remember"
                            class="flex items-center space-x-3"
                        >
                            <Checkbox id="remember" name="remember" />
                            <span>Remember me</span>
                        </Label>
                    </div>

                    <Button
                        type="submit"
                        class="mt-4 w-full"
                        :disabled="processing"
                        data-test="login-button"
                    >
                        <Spinner v-if="processing" />
                        Log in
                    </Button>

                    <Button
                        v-if="canUseGoogle"
                        as-child
                        variant="outline"
                        class="w-full"
                    >
                        <a
                            :href="googleRedirect().url"
                            :tabindex="5"
                            data-test="google-login-button"
                        >
                            <PhGoogleLogo :size="16" />
                            Log in with Google
                        </a>
                    </Button>
                </div>

                <div
                    v-if="canRegister"
                    class="text-center text-sm text-muted-foreground"
                >
                    Do not have an account?
                    <TextLink
                        :href="register()"
                        class="underline underline-offset-4"
                        >Sign up</TextLink
                    >
                </div>
            </Form>
        </div>
    </AuthBase>
</template>
