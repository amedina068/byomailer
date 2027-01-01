<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useActiveUrl } from '@/composables/useActiveUrl';
import { type NavItem } from '@/types';

interface NavGroup {
    label: string | null;
    items: NavItem[];
}

const props = defineProps<{
    items: NavItem[];
}>();

const { urlIsActive } = useActiveUrl();
const { state } = useSidebar();

/** The collapsed menu shows the help line in its own tooltip. */
const tooltipOf = (item: NavItem): string =>
    item.description ? `${item.title}: ${item.description}` : item.title;

const groups = computed<NavGroup[]>(() => {
    const out: NavGroup[] = [];
    for (const item of props.items) {
        const label = item.group ?? null;
        const last = out[out.length - 1];
        if (last && last.label === label) {
            last.items.push(item);
        } else {
            out.push({ label, items: [item] });
        }
    }
    return out;
});
</script>

<template>
    <SidebarGroup
        v-for="(group, idx) in groups"
        :key="group.label ?? `group-${idx}`"
        class="px-2 py-0"
    >
        <SidebarGroupLabel v-if="group.label">{{
            group.label
        }}</SidebarGroupLabel>
        <SidebarMenu>
            <SidebarMenuItem v-for="item in group.items" :key="item.title">
                <SidebarMenuButton
                    as-child
                    :is-active="urlIsActive(item.href)"
                    :tooltip="tooltipOf(item)"
                >
                    <Link
                        :href="item.href"
                        :title="
                            state === 'expanded' ? item.description : undefined
                        "
                    >
                        <component :is="item.icon" />
                        <span>{{ item.title }}</span>
                    </Link>
                </SidebarMenuButton>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
</template>
