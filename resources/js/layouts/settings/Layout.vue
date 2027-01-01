<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { useActiveUrl } from '@/composables/useActiveUrl';
import { useIsAdmin } from '@/composables/useIsAdmin';
import { toUrl } from '@/lib/utils';
import { index as apiTokens } from '@/routes/api-tokens';
import { edit as editAppearance } from '@/routes/appearance';
import { index as emailCredentials } from '@/routes/email-credentials';
import { index as emailIdentities } from '@/routes/identities';
import { edit as editProfile } from '@/routes/profile';
import { index as storageSetting } from '@/routes/storage-setting';
import { index as teamIndex } from '@/routes/team';
import { show } from '@/routes/two-factor';
import { edit as editPassword } from '@/routes/user-password';
import { index as webhooks } from '@/routes/webhooks';
import { type NavItem } from '@/types';

const sidebarNavItems: NavItem[] = [
    {
        title: 'Profile',
        description:
            'Change your name, your email address and the settings of your team.',
        href: editProfile(),
    },
    {
        title: 'Password',
        description: 'Change the password that you use to log in.',
        href: editPassword(),
    },
    {
        title: 'Two-Factor Auth',
        description:
            'Add a second login step with a code from an app on your phone.',
        href: show(),
    },
    {
        title: 'Email identities',
        description:
            'Add and verify the domains and the addresses that you send email from.',
        href: emailIdentities(),
    },
    {
        title: 'AWS credentials',
        description:
            'Connect the AWS account that sends your email through Amazon SES.',
        href: emailCredentials(),
    },
    {
        title: 'Storage',
        description:
            'Keep the images of your emails in your own storage bucket.',
        href: storageSetting(),
    },
    {
        title: 'Team',
        description: 'Invite teammates and give each teammate a role.',
        href: teamIndex(),
    },
    {
        title: 'API Tokens',
        description:
            'Create the keys that other apps use to connect to your account.',
        href: apiTokens(),
    },
    {
        title: 'Webhooks',
        description: 'Send email events to your own systems as they occur.',
        href: webhooks(),
    },
    {
        title: 'Appearance',
        description:
            'Choose the light theme, the dark theme or the theme of your system.',
        href: editAppearance(),
    },
];

const isAdmin = useIsAdmin();

// These pages refuse a user who is not an admin.
const adminOnlyUrls = [
    emailIdentities().url,
    emailCredentials().url,
    storageSetting().url,
    webhooks().url,
];

const visibleNavItems = computed(() =>
    sidebarNavItems.filter(
        (item) => isAdmin.value || !adminOnlyUrls.includes(toUrl(item.href)),
    ),
);

const { urlIsActive } = useActiveUrl();

/** The subtitle says what the open settings page does. */
const activeDescription = computed(
    () =>
        visibleNavItems.value.find((item) => urlIsActive(item.href))
            ?.description ?? 'Manage your profile and account settings',
);
</script>

<template>
    <div class="px-4 py-6">
        <Heading title="Settings" :description="activeDescription" />

        <div class="flex flex-col lg:flex-row lg:space-x-12">
            <aside class="w-full max-w-xl lg:w-48">
                <nav
                    class="flex flex-col space-y-1 space-x-0"
                    aria-label="Settings"
                >
                    <Button
                        v-for="item in visibleNavItems"
                        :key="toUrl(item.href)"
                        variant="ghost"
                        :class="[
                            'w-full justify-start',
                            { 'bg-muted': urlIsActive(item.href) },
                        ]"
                        as-child
                    >
                        <Link :href="item.href">
                            <component :is="item.icon" class="h-4 w-4" />
                            {{ item.title }}
                        </Link>
                    </Button>
                </nav>
            </aside>

            <Separator class="my-6 lg:hidden" />

            <div class="flex-1 md:max-w-2xl">
                <section class="space-y-12">
                    <slot />
                </section>
            </div>
        </div>
    </div>
</template>
