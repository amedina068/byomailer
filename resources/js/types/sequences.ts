/** One stored sequence status and its label, from the `sequenceStatuses` prop. Sequences and steps use the same statuses. */
export interface SequenceStatusOption {
    value: string;
    label: string;
}

/** The label of a sequence or step status. An unknown status shows its value. */
export function sequenceStatusLabel(
    statuses: SequenceStatusOption[],
    status: string,
): string {
    return statuses.find((option) => option.value === status)?.label ?? status;
}

export interface StepTotals {
    contacts: number;
    unsubscribed: number;
    clicked: number;
}

export interface SequenceTotals extends StepTotals {
    completed: number;
}

export interface MailMetrics {
    total: number;
    sent: number;
    delivered: number;
    pending: number;
    skipped: number;
    opened: number;
    bounced: number;
    unsubscribed: number;
    complained: number;
    delivery_rate: number | null;
    open_rate: number | null;
    unsubscribe_rate: number | null;
}

/** The deferred `stats` prop of the sequence page. The step records use the step id as the key. */
export interface SequencePageStats {
    sequence: SequenceTotals;
    steps: Record<number, StepTotals>;
    sequenceMails: MailMetrics;
    stepMails: Record<number, MailMetrics>;
}
