<script setup lang="ts">
import type { SwitchRootEmits, SwitchRootProps } from 'reka-ui'
import type { HTMLAttributes } from 'vue'
import { SwitchRoot, SwitchThumb, useForwardPropsEmits } from 'reka-ui'
import { cn } from '@/lib/utils'

const props = defineProps<SwitchRootProps & { class?: HTMLAttributes['class'] }>()
const emits = defineEmits<SwitchRootEmits>()

const forwarded = useForwardPropsEmits(props, emits)
</script>

<!--
    The root is the tap target. On touch it is 44 x 44 px, and the track
    inside keeps the 36 x 20 px look.
-->
<template>
    <SwitchRoot
        data-slot="switch"
        v-bind="forwarded"
        :class="
            cn(
                'peer group/switch inline-flex shrink-0 cursor-pointer items-center justify-center rounded-full focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50 touch:size-11',
                props.class,
            )
        "
    >
        <span
            data-slot="switch-track"
            class="inline-flex h-5 w-9 shrink-0 items-center rounded-full border-2 border-transparent shadow-xs ring-ring ring-offset-background transition-colors group-focus-visible/switch:ring-2 group-focus-visible/switch:ring-offset-2 group-data-[state=checked]/switch:bg-primary group-data-[state=unchecked]/switch:bg-input"
        >
            <SwitchThumb
                :class="
                    cn(
                        'pointer-events-none block h-4 w-4 rounded-full bg-background shadow-lg ring-0 transition-transform data-[state=checked]:translate-x-4 data-[state=unchecked]:translate-x-0',
                    )
                "
            />
        </span>
    </SwitchRoot>
</template>
