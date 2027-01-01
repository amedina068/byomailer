export type TriggerType =
    | 'contact_added_to_list'
    | 'removed_from_list'
    | 'tag_added'
    | 'removed_tag'
    | 'added_to_sequence'
    | 'sequence_finished'
    | 'attribute_changed'
    | 'contact_subscribed'
    | 'contact_resubscribed'
    | 'api'
    | 'link_clicked';

export type ActionType =
    | 'add_tag'
    | 'remove_tag'
    | 'add_list'
    | 'remove_list'
    | 'add_sequence'
    | 'unsubscribe_contact'
    | 'webhook'
    | 'set_attribute'
    | 'remove_from_sequence'
    | 'exit_automation'
    | 'start_automation'
    | 'send_email';

export type ConditionBranchType =
    | 'has_tag'
    | 'not_has_tag'
    | 'in_list'
    | 'not_in_list'
    | 'subscribed_to_topic'
    | 'not_subscribed_to_topic'
    | 'in_sequence'
    | 'not_in_sequence'
    | 'opened_email'
    | 'clicked_email'
    | 'attribute'
    | 'in_segment'
    | 'not_in_segment'
    | 'random_split';

export type WorkflowNodeType = 'trigger' | 'action' | 'delay' | 'condition';

export type ReentryMode = 'never' | 'after_exit';

/** The server limit in VisualAutomationReentry::MAX_WAIT_DAYS. */
export const REENTRY_MAX_WAIT_DAYS = 365;

export const REENTRY_OPTIONS: Array<{ value: ReentryMode; label: string }> = [
    { value: 'never', label: 'Only one time' },
    { value: 'after_exit', label: 'Again after the contact leaves' },
];

export interface SelectOption {
    id: number;
    name: string;
    status?: string;
}

export const TRIGGER_LABELS: Record<TriggerType, string> = {
    contact_added_to_list: 'Contact added to list',
    removed_from_list: 'Removed from list',
    tag_added: 'Tag added',
    removed_tag: 'Tag removed',
    added_to_sequence: 'Added to sequence',
    sequence_finished: 'Sequence finished',
    attribute_changed: 'Custom attribute changed',
    contact_subscribed: 'Contact subscribed',
    contact_resubscribed: 'Contact resubscribed',
    api: 'API call',
    link_clicked: 'Link clicked',
};

/** The help text of the trigger types that have no tag, list or sequence. */
export const TRIGGER_HELP: Partial<Record<TriggerType, string>> = {
    contact_subscribed:
        'Starts when a contact confirms the subscription to a list for the first time.',
    contact_resubscribed:
        'Starts when an unsubscribed contact subscribes again.',
    api: 'Starts when an API call names a contact. Send a POST request with a contact_id or an email.',
};

export const ACTION_LABELS: Record<ActionType, string> = {
    add_tag: 'Add tag',
    remove_tag: 'Remove tag',
    add_list: 'Add to list',
    remove_list: 'Remove from list',
    add_sequence: 'Add to sequence',
    unsubscribe_contact: 'Unsubscribe contact',
    webhook: 'Send webhook',
    set_attribute: 'Set attribute',
    remove_from_sequence: 'Remove from sequence',
    exit_automation: 'Exit automation',
    start_automation: 'Start another automation',
    send_email: 'Send email',
};

export const CONDITION_LABELS: Record<ConditionBranchType, string> = {
    has_tag: 'Has tag',
    not_has_tag: 'Does not have tag',
    in_list: 'In list',
    not_in_list: 'Not in list',
    subscribed_to_topic: 'Subscribed to topic',
    not_subscribed_to_topic: 'Not subscribed to topic',
    in_sequence: 'In sequence',
    not_in_sequence: 'Not in sequence',
    opened_email: 'Opened an email',
    clicked_email: 'Clicked an email',
    attribute: 'Attribute matches',
    in_segment: 'In segment',
    not_in_segment: 'Not in segment',
    random_split: 'Random split',
};

/** The numbers of a send_email node. Each number counts distinct contacts. */
export interface EmailStats {
    sent: number;
    delivered: number;
    opened: number;
    clicked: number;
    bounced: number;
    unsubscribed: number;
    failed: number;
}

/** The email of a send_email node (VisualAutomationEmailResource). */
export interface AutomationEmail {
    id: number;
    node_id: string;
    subject: string | null;
    preview_text: string | null;
    html_content: string | null;
    template_slot_content: string | null;
    email_identity_id: number | null;
    email_template_id: number | null;
    email_template: {
        id: number;
        name: string;
        html_content: string;
        is_default: boolean;
    } | null;
    sender: { email: string; name: string | null; verified: boolean } | null;
    stats: EmailStats;
}

/** A sender that the email editor offers. */
export interface EmailIdentityOption {
    id: number;
    email: string;
    name?: string | null;
    identity_status?: string;
}
