<script setup lang="ts">
import '@vue-flow/core/dist/style.css';
import '@vue-flow/core/dist/theme-default.css';

import {
    PhCornersOut,
    PhMagnifyingGlassMinus,
    PhMagnifyingGlassPlus,
} from '@phosphor-icons/vue';
import { Background } from '@vue-flow/background';
import type {
    Edge,
    FitViewParams,
    Node,
    NodeTypesObject,
} from '@vue-flow/core';
import { Panel, VueFlow, useVueFlow } from '@vue-flow/core';
import { nextTick, onMounted, ref } from 'vue';

import { Button } from '@/components/ui/button';

defineProps<{
    nodes: Node[];
    edges: Edge[];
    nodeTypes: NodeTypesObject;
}>();

// One store for each canvas. The id lets this component call the store
// before <VueFlow> mounts.
const flowId = `visual-automation-${crypto.randomUUID()}`;
const { fitView, zoomIn, zoomOut, onNodesInitialized, areNodesInitialized } =
    useVueFlow(flowId);

const container = ref<HTMLElement | null>(null);

const FIT: FitViewParams = { padding: 0.15, maxZoom: 1, duration: 200 };

// A fit waits until Vue Flow has measured the new nodes. Without the
// measures, fitView ignores the new nodes.
let pending: FitViewParams | null = null;

const flush = () => {
    if (pending) {
        const params = pending;
        pending = null;
        fitView(params);
    }
};

const schedule = (params: FitViewParams) => {
    pending = params;
    nextTick(() =>
        requestAnimationFrame(() => {
            if (areNodesInitialized.value) {
                flush();
            }
        }),
    );
};

onNodesInitialized(flush);

/** Fits all nodes in the canvas, after the next render. */
const requestFit = () => schedule(FIT);

/** Moves the canvas and the page to one node, for example a node with an error. */
const focusNode = (nodeId: string) => {
    container.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    schedule({ nodes: [nodeId], padding: 0.6, maxZoom: 1, duration: 300 });
};

onMounted(requestFit);

defineExpose({ requestFit, focusNode });
</script>

<template>
    <div
        ref="container"
        class="builder-canvas h-[600px] rounded-[var(--bm-radius-md)] border border-dashed border-border"
    >
        <VueFlow
            :id="flowId"
            :nodes="nodes"
            :edges="edges"
            class="h-full w-full"
            :min-zoom="0.1"
            :max-zoom="1.5"
            :nodes-draggable="false"
            :nodes-connectable="false"
            :node-types="nodeTypes"
        >
            <Background pattern-color="var(--border)" />
            <Panel position="top-right" class="flex flex-col gap-1">
                <Button
                    type="button"
                    variant="outline"
                    size="icon-sm"
                    aria-label="Zoom in"
                    @click="zoomIn({ duration: 150 })"
                >
                    <PhMagnifyingGlassPlus :size="16" />
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="icon-sm"
                    aria-label="Zoom out"
                    @click="zoomOut({ duration: 150 })"
                >
                    <PhMagnifyingGlassMinus :size="16" />
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="icon-sm"
                    aria-label="Fit all steps in view"
                    @click="fitView(FIT)"
                >
                    <PhCornersOut :size="16" />
                </Button>
            </Panel>
        </VueFlow>
    </div>
</template>

<style scoped>
/* Vue Flow gives each node wrapper a tab stop. Show where the focus is. */
.builder-canvas :deep(.vue-flow__node:focus-visible) {
    outline: 2px solid var(--ring);
    outline-offset: 3px;
    border-radius: var(--bm-radius-md);
}
</style>
