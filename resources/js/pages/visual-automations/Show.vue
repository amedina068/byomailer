<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { PhPlus } from '@phosphor-icons/vue';
import type { Edge, Node, NodeTypesObject } from '@vue-flow/core';
import { computed, provide, ref, watchEffect } from 'vue';

import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import BuilderCanvas from '@/components/visual-automations/BuilderCanvas.vue';
import {
    type AddStepContext,
    type BuilderContext,
    builderKey,
} from '@/components/visual-automations/builderContext';
import { emailNodeContext } from '@/components/visual-automations/emailNode';
import { useGoalRules } from '@/components/visual-automations/goalRules';
import GoalRulesPanel from '@/components/visual-automations/GoalRulesPanel.vue';
import {
    calculatePlaceholders,
    layoutWorkflow,
    type WorkflowEdge,
    type WorkflowNode,
} from '@/components/visual-automations/layoutWorkflow';
import ActionNode from '@/components/visual-automations/nodes/ActionNode.vue';
import AddStepNode from '@/components/visual-automations/nodes/AddStepNode.vue';
import ConditionNode from '@/components/visual-automations/nodes/ConditionNode.vue';
import DelayNode from '@/components/visual-automations/nodes/DelayNode.vue';
import InsertStepNode from '@/components/visual-automations/nodes/InsertStepNode.vue';
import TriggerNode from '@/components/visual-automations/nodes/TriggerNode.vue';
import ReentryPanel from '@/components/visual-automations/ReentryPanel.vue';
import type {
    ActionType,
    AutomationEmail,
    EmailIdentityOption,
    ReentryMode,
    SelectOption,
    WorkflowNodeType,
} from '@/components/visual-automations/types';
import {
    ADDABLE_STEPS,
    type AddableStep,
    buildDefaultWorkflow,
    createNode,
    newEdgeId,
} from '@/components/visual-automations/workflowDefaults';
import {
    addTrigger,
    appendNode,
    deleteImpact,
    describeDelete,
    insertNodeOnEdge,
    removeNode,
    triggerCount,
    type Workflow,
} from '@/components/visual-automations/workflowGraph';
import {
    clientWorkflowErrors,
    mapWorkflowErrors,
    MAX_TRIGGERS,
    repairConditionHandles,
} from '@/components/visual-automations/workflowRules';
import { useStatusToggle } from '@/composables/useStatusToggle';
import { toast } from '@/composables/useToast';
import { useUnsavedChangesGuard } from '@/composables/useUnsavedChangesGuard';
import AppLayout from '@/layouts/AppLayout.vue';
import { trigger as apiTriggerRoute } from '@/routes/api/v1/visual-automations';
import {
    index as indexRoute,
    store as storeRoute,
    update as updateRoute,
} from '@/routes/visual-automations';
import automationContacts from '@/routes/visual-automations/contacts';
import nodeContacts from '@/routes/visual-automations/nodes/contacts';
import statusRoute from '@/routes/visual-automations/status';

type ViewMode = 'create' | 'edit';

interface Automation {
    id: number;
    name: string;
    status: string;
    workflow: { nodes: WorkflowNode[]; edges: WorkflowEdge[] };
    enrollments_count: number;
    reentry?: ReentryMode;
    reentry_wait_days?: number | null;
}

const props = defineProps<{
    mode: ViewMode;
    automation: Automation | null;
    lists: SelectOption[];
    tags: SelectOption[];
    topics?: SelectOption[];
    sequences: SelectOption[];
    automations?: SelectOption[];
    webhookSecret?: string | null;
    segments?: SelectOption[];
    attributes?: string[];
    linkNames?: string[];
    nodeStepCounts?: Record<string, number>;
    emails?: Record<string, AutomationEmail>;
    emailIdentities?: EmailIdentityOption[];
}>();

const nodeTypes: NodeTypesObject = {
    trigger: TriggerNode,
    action: ActionNode,
    delay: DelayNode,
    condition: ConditionNode,
    'add-step': AddStepNode,
    'insert-step': InsertStepNode,
};

const catalogs = () => ({
    lists: props.lists,
    tags: props.tags,
    topics: props.topics ?? [],
    sequences: props.sequences,
    automations: props.automations ?? [],
    segments: props.segments ?? [],
});

// --- workflow state ---

const initial: Workflow = JSON.parse(
    JSON.stringify(
        props.automation?.workflow ?? buildDefaultWorkflow(catalogs()),
    ),
);
// An older bug saved condition edges with no handle. The repair is an
// unsaved change, so a save or a go-live stores it.
const repaired = repairConditionHandles(initial);

const workflowNodes = ref<WorkflowNode[]>(repaired.nodes);
const goalRules = useGoalRules(props.automation?.workflow);
const workflowEdges = ref<WorkflowEdge[]>(repaired.edges);

const currentWorkflow = (): Workflow => ({
    nodes: workflowNodes.value,
    edges: workflowEdges.value,
});

const canvas = ref<InstanceType<typeof BuilderCanvas> | null>(null);

const setWorkflow = (next: Workflow) => {
    workflowNodes.value = next.nodes;
    workflowEdges.value = next.edges;
    canvas.value?.requestFit();
};

// --- validation errors on the nodes ---

const nodeErrors = ref<Record<string, string[]>>({});
const generalErrors = ref<string[]>([]);
const stepsWithErrors = computed(() => Object.keys(nodeErrors.value).length);

const showErrors = (
    errors: Record<string, string | undefined>,
    sent: Workflow,
) => {
    const mapped = mapWorkflowErrors(errors, sent);
    goalRules.showErrors(errors);
    nodeErrors.value = mapped.byNode;
    generalErrors.value = mapped.general;

    if (mapped.firstNodeId) {
        canvas.value?.focusNode(mapped.firstNodeId);
    }
};

// Returns false and shows the errors when the browser finds a problem.
const passesBrowserCheck = (): boolean => {
    const errors = {
        ...clientWorkflowErrors(currentWorkflow()),
        ...goalRules.browserErrors(),
    };

    if (!Object.keys(errors).length) {
        return true;
    }

    showErrors(errors, currentWorkflow());

    return false;
};

// --- status ---

const automationStatus = ref(props.automation?.status ?? 'draft');

const isEditable = computed(
    () => props.mode === 'create' || automationStatus.value !== 'live',
);

// A stopped automation with enrollments ran before, so it is paused.
const statusLabel = computed(() => {
    if (automationStatus.value === 'live') return 'Live';
    return (props.automation?.enrollments_count ?? 0) > 0 ? 'Paused' : 'Draft';
});

// --- layout computation ---

const renderedNodes = ref<Node[]>([]);
const renderedEdges = ref<Edge[]>([]);

watchEffect(() => {
    const positioned = layoutWorkflow(workflowNodes.value, workflowEdges.value);

    // A read-only canvas has no add or insert buttons.
    const placeholders = isEditable.value
        ? calculatePlaceholders(positioned, workflowEdges.value)
        : [];

    // Separate endpoint placeholders (open handles) from insert placeholders (on existing edges)
    const endpointPlaceholders = placeholders.filter((p) => !p.insertOnEdgeId);
    const insertPlaceholders = placeholders.filter((p) => !!p.insertOnEdgeId);

    const counts = props.nodeStepCounts ?? {};

    const realNodes: Node[] = positioned.map((n) => ({
        id: n.id,
        type: n.type,
        position: n.position,
        data: {
            ...n.data,
            contactCount: counts[n.id] ?? 0,
            errors: nodeErrors.value[n.id],
        },
        draggable: false,
    }));

    const endpointNodes: Node[] = endpointPlaceholders.map((p) => ({
        id: p.id,
        type: 'add-step',
        position: p.position,
        data: {
            sourceId: p.sourceId,
            sourceHandle: p.sourceHandle,
            label: p.label,
        },
        draggable: false,
    }));

    const insertNodes: Node[] = insertPlaceholders.map((p) => ({
        id: p.id,
        type: 'insert-step',
        position: p.position,
        data: {
            sourceId: p.sourceId,
            sourceHandle: p.sourceHandle,
            insertOnEdgeId: p.insertOnEdgeId,
        },
        draggable: false,
    }));

    renderedNodes.value = [...realNodes, ...endpointNodes, ...insertNodes];

    const realEdges: Edge[] = workflowEdges.value.map((e) => ({
        id: e.id,
        source: e.source,
        target: e.target,
        sourceHandle: e.sourceHandle ?? undefined,
        targetHandle: e.targetHandle ?? undefined,
        animated: false,
    }));

    const endpointEdges: Edge[] = endpointPlaceholders.map((p) => ({
        id: `${p.id}-edge`,
        source: p.sourceId,
        target: p.id,
        sourceHandle: p.sourceHandle ?? undefined,
        animated: true,
        style: { strokeDasharray: '5 5', opacity: 0.4 },
    }));

    renderedEdges.value = [...realEdges, ...endpointEdges];
});

// --- node CRUD ---

const addNode = (
    type: WorkflowNodeType,
    context: AddStepContext,
    data?: Record<string, unknown>,
) => {
    if (!isEditable.value) return;

    const node = createNode(type, catalogs(), undefined, data);
    const next = context.insertOnEdgeId
        ? insertNodeOnEdge(
              currentWorkflow(),
              context.insertOnEdgeId,
              node,
              newEdgeId,
          )
        : appendNode(
              currentWorkflow(),
              context.sourceId,
              context.sourceHandle,
              node,
              newEdgeId,
          );

    if (next) {
        setWorkflow(next);
    }
};

// --- entry points: each trigger starts its own path ---

const entryPointCount = computed(() => triggerCount(currentWorkflow()));

const addEntryPoint = () => {
    if (!isEditable.value) return;

    const next = addTrigger(
        currentWorkflow(),
        createNode('trigger', catalogs()),
    );

    if (next) {
        setWorkflow(next);
    }
};

const updateNodeData = (nodeId: string, updates: Record<string, unknown>) => {
    if (!isEditable.value) return;
    workflowNodes.value = workflowNodes.value.map((node) => {
        if (node.id !== nodeId) return node;
        return { ...node, data: { ...node.data, ...updates } };
    });

    // A change of the step clears its old errors.
    if (nodeErrors.value[nodeId]) {
        const rest = { ...nodeErrors.value };
        delete rest[nodeId];
        nodeErrors.value = rest;
    }
};

// --- delete confirmation modal ---

const confirmingDeleteNodeId = ref<string | null>(null);

const confirmRemoveNode = (nodeId: string) => {
    confirmingDeleteNodeId.value = nodeId;
};

const deleteText = computed(() => {
    const id = confirmingDeleteNodeId.value;
    const impact = id
        ? deleteImpact(currentWorkflow(), id, props.nodeStepCounts ?? {})
        : null;
    return impact ? describeDelete(impact) : null;
});

const deleteDialogOpen = computed({
    get: () => confirmingDeleteNodeId.value !== null,
    set: (open: boolean) => {
        if (!open) confirmingDeleteNodeId.value = null;
    },
});

const executeRemoveNode = () => {
    const id = confirmingDeleteNodeId.value;
    if (id) {
        setWorkflow(removeNode(currentWorkflow(), id, newEdgeId));
        confirmingDeleteNodeId.value = null;
    }
};

// --- add step modal ---

const isAddStepModalOpen = ref(false);
const pendingAddContext = ref<AddStepContext | null>(null);

const openAddStepModal = (context: AddStepContext) => {
    if (!isEditable.value) return;
    pendingAddContext.value = context;
    isAddStepModalOpen.value = true;
};

const closeAddStepModal = () => {
    pendingAddContext.value = null;
    isAddStepModalOpen.value = false;
};

const addNodeFromModal = (option: AddableStep) => {
    if (!pendingAddContext.value) return;
    addNode(option.type, pendingAddContext.value, option.data);
    closeAddStepModal();
};

// --- provide builder context ---

provide<BuilderContext>(builderKey, {
    get lists() {
        return props.lists;
    },
    get tags() {
        return props.tags;
    },
    get topics() {
        return props.topics ?? [];
    },
    get sequences() {
        return props.sequences;
    },
    get automations() {
        return props.automations ?? [];
    },
    get webhookSecret() {
        return props.webhookSecret ?? null;
    },
    get segments() {
        return props.segments ?? [];
    },
    get attributes() {
        return props.attributes ?? [];
    },
    get linkNames() {
        return props.linkNames ?? [];
    },
    get triggerCount() {
        return entryPointCount.value;
    },
    // The server render has no window, so it shows the path only.
    get apiTriggerUrl() {
        if (!props.automation) return null;
        const origin =
            typeof window === 'undefined' ? '' : window.location.origin;
        return `${origin}${apiTriggerRoute.url(props.automation.id)}`;
    },
    get isEditable() {
        return isEditable.value;
    },
    emailNodes: emailNodeContext(() => props),
    nodeContactsUrl: props.automation
        ? (nodeId: string) =>
              nodeContacts.index([props.automation!.id, nodeId]).url
        : null,
    updateNodeData,
    confirmRemoveNode,
    openAddStepModal,
});

// --- form submission ---

const workflowFormData = (): Record<string, object[]> => ({
    nodes: workflowNodes.value,
    edges: workflowEdges.value,
    ...goalRules.data(),
});

const form = useForm({
    name: props.automation?.name ?? '',
    reentry: props.automation?.reentry ?? ('never' as ReentryMode),
    reentry_wait_days: props.automation?.reentry_wait_days ?? null,
    workflow: workflowFormData(),
});

const settingsState = () => ({
    name: form.name,
    reentry: form.reentry,
    reentry_wait_days: form.reentry_wait_days,
});

const editedState = (): string =>
    JSON.stringify({ ...settingsState(), ...workflowFormData() });
// The state as it came from the server, before the handle repair.
const savedState = ref(
    JSON.stringify({ ...settingsState(), ...initial, ...goalRules.data() }),
);

const isDirty = (): boolean =>
    isEditable.value && editedState() !== savedState.value;

const leaveGuard = useUnsavedChangesGuard(isDirty);

const leaveDialogOpen = computed({
    get: () => leaveGuard.pendingUrl.value !== null,
    set: (open: boolean) => {
        if (!open) leaveGuard.stay();
    },
});

const onSaved = (message: string) => {
    savedState.value = editedState();
    nodeErrors.value = {};
    generalErrors.value = [];
    goalRules.showErrors({});
    toast.success(message);
};

const saveWorkflow = (onSuccess?: () => void, onFailed?: () => void) => {
    if (!passesBrowserCheck()) {
        onFailed?.();
        return;
    }

    const sent = currentWorkflow();
    form.workflow = workflowFormData();
    form.put(updateRoute(props.automation!.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            onSaved('Automation saved.');
            onSuccess?.();
        },
        onError: (errors) => {
            showErrors(errors, sent);
            onFailed?.();
        },
    });
};

const statusToggle = useStatusToggle({
    url: () => statusRoute.update(props.automation!.id).url,
    isLive: () => automationStatus.value === 'live',
    unsavedChanges: {
        isDirty,
        save: saveWorkflow,
    },
    onChanged: (status) => (automationStatus.value = status),
    onErrors: (errors) => showErrors(errors, currentWorkflow()),
});

const breadcrumbs = computed(() => {
    const crumbs = [{ title: 'Visual Automations', href: indexRoute().url }];
    if (props.mode === 'edit' && props.automation) {
        crumbs.push({ title: props.automation.name, href: '#' });
    } else {
        crumbs.push({ title: 'Create', href: '#' });
    }
    return crumbs;
});

const pageTitle = computed(() =>
    props.mode === 'edit'
        ? `${props.automation?.name ?? 'Edit'}`
        : 'Create Visual Automation',
);

const draftSequenceIds = computed(() => {
    const ids = new Set<number>();
    for (const sequence of props.sequences) {
        if (sequence.status && sequence.status !== 'live') {
            ids.add(sequence.id);
        }
    }
    return ids;
});

const hasAddSequenceWithDraft = computed(() =>
    workflowNodes.value.some((node) => {
        if (node.type !== 'action') {
            return false;
        }
        const data = (node.data ?? {}) as {
            action_type?: ActionType;
            value?: number | null;
        };
        return (
            data.action_type === 'add_sequence' &&
            data.value != null &&
            draftSequenceIds.value.has(data.value)
        );
    }),
);

const submit = () => {
    form.workflow = workflowFormData();

    if (props.mode === 'edit' && props.automation) {
        saveWorkflow();
    } else if (passesBrowserCheck()) {
        const sent = currentWorkflow();
        form.post(storeRoute().url, {
            onSuccess: () => onSaved('Automation created.'),
            onError: (errors) => showErrors(errors, sent),
        });
    }
};
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="pageTitle" />

        <!-- The bottom margin keeps Save clear of the fixed Setup Guide button. -->
        <section
            class="mb-24 space-y-6 rounded-xl border border-sidebar-border/60 bg-card p-6 shadow-sm dark:border-sidebar-border"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-semibold text-foreground">
                        {{
                            mode === 'edit'
                                ? automation?.name
                                : 'Visual Automation Builder'
                        }}
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        Design multi-step workflows with triggers, actions,
                        delays, and branching conditions.
                    </p>
                </div>
                <div
                    v-if="mode === 'edit' && automation"
                    class="flex items-center gap-3"
                >
                    <Link
                        :href="automationContacts.index(automation.id).url"
                        class="text-xs text-muted-foreground hover:text-primary hover:underline"
                    >
                        {{ automation.enrollments_count }} enrolled
                    </Link>
                    <button
                        type="button"
                        class="relative inline-flex h-6 w-11 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors duration-200 ease-in-out focus:ring-2 focus:ring-ring focus:ring-offset-2 focus:outline-none"
                        :class="
                            automationStatus === 'live'
                                ? 'bg-emerald-500'
                                : 'bg-muted'
                        "
                        role="switch"
                        aria-label="Live"
                        :aria-checked="automationStatus === 'live'"
                        @click="statusToggle.request"
                    >
                        <span
                            class="pointer-events-none inline-block h-5 w-5 rounded-full bg-white shadow ring-0 transition duration-200 ease-in-out"
                            :class="
                                automationStatus === 'live'
                                    ? 'translate-x-5'
                                    : 'translate-x-0'
                            "
                        />
                    </button>
                    <span
                        class="text-sm font-medium"
                        :class="
                            automationStatus === 'live'
                                ? 'text-emerald-500'
                                : 'text-muted-foreground'
                        "
                    >
                        {{ statusLabel }}
                    </span>
                </div>
            </div>

            <div class="grid gap-2">
                <label class="text-sm font-medium" for="name">
                    Automation name
                </label>
                <input
                    id="name"
                    v-model="form.name"
                    name="name"
                    type="text"
                    :disabled="!isEditable"
                    class="rounded-lg border border-border bg-background px-3 py-2 text-sm disabled:opacity-50"
                    placeholder="New subscriber nurture"
                />
                <InputError :message="form.errors.name" />
            </div>

            <ReentryPanel
                v-model:reentry="form.reentry"
                v-model:wait-days="form.reentry_wait_days"
                :disabled="!isEditable"
                :errors="form.errors"
            />

            <GoalRulesPanel
                v-model:goals="goalRules.state.goals"
                v-model:exit-conditions="goalRules.state.exit_conditions"
                :catalogs="catalogs()"
                :errors="goalRules.state.errors"
                :disabled="!isEditable"
            />

            <p
                v-if="!isEditable"
                class="rounded-[var(--bm-radius)] border px-3 py-2 text-sm"
                style="
                    color: var(--bm-text-2);
                    background-color: var(--bm-surface-2);
                    border-color: var(--bm-border);
                "
            >
                This automation is live, so you cannot edit it. Pause the
                automation to edit it.
            </p>

            <div
                v-if="isEditable"
                class="flex flex-wrap items-center justify-between gap-3"
            >
                <p class="text-sm text-muted-foreground">
                    Each trigger is an entry point with its own path.
                    <span class="font-[family-name:var(--bm-font-mono)]">
                        {{ entryPointCount }}/{{ MAX_TRIGGERS }}
                    </span>
                    entry points.
                </p>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    :disabled="entryPointCount >= MAX_TRIGGERS"
                    @click="addEntryPoint"
                >
                    <PhPlus :size="16" />
                    Add entry point
                </Button>
            </div>

            <BuilderCanvas
                ref="canvas"
                :nodes="renderedNodes"
                :edges="renderedEdges"
                :node-types="nodeTypes"
            />

            <div
                v-if="stepsWithErrors || generalErrors.length"
                role="alert"
                class="grid gap-1"
            >
                <InputError
                    v-if="stepsWithErrors"
                    :message="`${stepsWithErrors === 1 ? '1 step has an error' : `${stepsWithErrors} steps have errors`}. Correct the steps with a red border, then save again.`"
                />
                <InputError
                    v-for="message in generalErrors"
                    :key="message"
                    :message="message"
                />
            </div>

            <p
                v-if="hasAddSequenceWithDraft"
                class="text-sm text-(--bm-warning)"
                role="status"
            >
                This automation adds contacts to a draft sequence. You can save
                it, but activate the sequence before the automation goes live.
            </p>

            <div class="flex items-center justify-between">
                <Link
                    :href="indexRoute().url"
                    class="text-sm font-medium text-muted-foreground underline-offset-4 hover:underline"
                >
                    {{ isEditable ? 'Cancel' : 'Back' }}
                </Link>
                <Button
                    v-if="isEditable"
                    type="button"
                    :disabled="form.processing"
                    @click="submit"
                >
                    {{ form.processing ? 'Saving...' : 'Save automation' }}
                </Button>
            </div>
        </section>

        <Dialog
            :open="isAddStepModalOpen"
            @update:open="(open: boolean) => !open && closeAddStepModal()"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Add next step</DialogTitle>
                    <DialogDescription>
                        Choose what comes next in this automation.
                    </DialogDescription>
                </DialogHeader>
                <div class="mt-4 grid gap-3">
                    <Button
                        v-for="option in ADDABLE_STEPS"
                        :key="option.key"
                        variant="outline"
                        class="flex h-auto flex-col items-start gap-1 text-left"
                        @click="addNodeFromModal(option)"
                    >
                        <span class="text-sm font-semibold text-foreground">
                            {{ option.title }}
                        </span>
                        <span class="text-xs text-muted-foreground">
                            {{ option.description }}
                        </span>
                    </Button>
                </div>
                <DialogFooter class="gap-2">
                    <Button variant="ghost" @click="closeAddStepModal">
                        Cancel
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
        <ConfirmDialog
            v-model:is-open="deleteDialogOpen"
            :title="deleteText?.title"
            :description="deleteText?.description"
            confirm-label="Delete"
            @confirm="executeRemoveNode"
        />
        <ConfirmDialog
            v-model:is-open="leaveDialogOpen"
            title="Leave without saving?"
            description="This automation has changes that are not saved. If you leave this page, you lose the changes."
            confirm-label="Leave"
            cancel-label="Stay"
            @confirm="leaveGuard.leave"
        />
        <Dialog
            :open="statusToggle.confirming"
            @update:open="
                (open: boolean) => !open && (statusToggle.confirming = false)
            "
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {{
                            automationStatus === 'live'
                                ? 'Pause automation'
                                : 'Go live'
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            automationStatus === 'live'
                                ? 'While the automation is paused, it enrolls no new contacts and runs no steps. Contacts already in the workflow continue when you resume it.'
                                : 'When the automation is live, it starts to process enrolled contacts. You cannot edit it while it is live. Unsaved changes are saved first.'
                        }}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <Button
                        variant="ghost"
                        @click="statusToggle.confirming = false"
                    >
                        Cancel
                    </Button>
                    <Button
                        :variant="
                            automationStatus === 'live' ? 'outline' : 'default'
                        "
                        :disabled="statusToggle.processing"
                        @click="statusToggle.confirm"
                    >
                        {{ automationStatus === 'live' ? 'Pause' : 'Go live' }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
