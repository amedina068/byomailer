import type { InjectionKey } from 'vue';

import type {
    AutomationEmail,
    EmailIdentityOption,
    SelectOption,
} from './types';

export interface AddStepContext {
    sourceId: string;
    sourceHandle: string | null;
    /** When inserting between nodes, the target edge ID to splice into */
    insertOnEdgeId?: string;
}

/** The emails of the send_email nodes, by node id. */
export interface EmailNodeContext {
    /** Null before the first save of the automation. */
    readonly automationId: number | null;
    readonly emails: Record<string, AutomationEmail>;
    readonly identities: EmailIdentityOption[];
}

export interface BuilderContext {
    readonly lists: SelectOption[];
    readonly tags: SelectOption[];
    readonly topics?: SelectOption[];
    readonly sequences: SelectOption[];
    readonly automations?: SelectOption[];
    /** The signing secret of the webhook actions. Null before the first save. */
    readonly webhookSecret?: string | null;
    readonly segments?: SelectOption[];
    /** The attribute names of the account, for the attribute condition and trigger. */
    readonly attributes?: string[];
    /** The link names that the emails of the account use, for the link trigger. */
    readonly linkNames?: string[];
    /** The number of triggers. A trigger can be deleted when there are two or more. */
    readonly triggerCount?: number;
    /** The URL of the API trigger endpoint, or null before the first save. */
    readonly apiTriggerUrl?: string | null;
    readonly emailNodes?: EmailNodeContext;
    isEditable: boolean;
    nodeContactsUrl: ((nodeId: string) => string) | null;
    updateNodeData: (nodeId: string, updates: Record<string, unknown>) => void;
    confirmRemoveNode: (nodeId: string) => void;
    openAddStepModal: (context: AddStepContext) => void;
}

export const builderKey: InjectionKey<BuilderContext> = Symbol('builder');
