<script setup lang="ts">
import type { CheckboxRootEmits, CheckboxRootProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { Check } from "lucide-vue-next"
import { CheckboxIndicator, CheckboxRoot, useForwardPropsEmits } from "reka-ui"
import { cn } from "@/lib/utils"

const props = defineProps<CheckboxRootProps & { class?: HTMLAttributes["class"] }>()
const emits = defineEmits<CheckboxRootEmits>()

const delegatedProps = reactiveOmit(props, "class")

const forwarded = useForwardPropsEmits(delegatedProps, emits)
</script>

<!--
  The root is the tap target. On touch it is 44 x 44 px, and the box inside
  keeps the 16 x 16 px look.
-->
<template>
  <CheckboxRoot
    v-slot="slotProps"
    data-slot="checkbox"
    v-bind="forwarded"
    :class="
      cn('peer group/checkbox inline-flex shrink-0 items-center justify-center rounded-[4px] outline-none disabled:cursor-not-allowed disabled:opacity-50 touch:size-11',
         props.class)"
  >
    <span
      data-slot="checkbox-box"
      class="border-input group-data-[state=checked]/checkbox:bg-primary group-data-[state=checked]/checkbox:text-primary-foreground group-data-[state=checked]/checkbox:border-primary group-focus-visible/checkbox:border-ring group-focus-visible/checkbox:ring-ring/50 group-aria-invalid/checkbox:ring-destructive/20 dark:group-aria-invalid/checkbox:ring-destructive/40 group-aria-invalid/checkbox:border-destructive grid size-4 shrink-0 place-content-center rounded-[4px] border shadow-xs transition-shadow group-focus-visible/checkbox:ring-[3px]"
    >
      <CheckboxIndicator
        data-slot="checkbox-indicator"
        class="grid place-content-center text-current transition-none"
      >
        <slot v-bind="slotProps">
          <Check class="size-3.5" />
        </slot>
      </CheckboxIndicator>
    </span>
  </CheckboxRoot>
</template>
