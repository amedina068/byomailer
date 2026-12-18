/**
 * The rules and the numbers of a send_email node. `emailProblems` copies
 * the activation rules of `VisualAutomationEmailRules` for a browser hint.
 * The server checks them again before the automation goes live.
 */
import type { EmailNodeContext } from './builderContext';
import type { AutomationEmail, EmailIdentityOption, EmailStats } from './types';

export const EMAIL_STAT_LABELS: Array<{
    key: keyof EmailStats;
    label: string;
}> = [
    { key: 'sent', label: 'Sent' },
    { key: 'delivered', label: 'Delivered' },
    { key: 'opened', label: 'Opened' },
    { key: 'clicked', label: 'Clicked' },
    { key: 'bounced', label: 'Bounced' },
    { key: 'unsubscribed', label: 'Unsubscribed' },
];

export const EMPTY_EMAIL_STATS: EmailStats = {
    sent: 0,
    delivered: 0,
    opened: 0,
    clicked: 0,
    bounced: 0,
    unsubscribed: 0,
    failed: 0,
};

export const NO_EMAIL_MESSAGE = 'Write the email of this step.';
export const SUBJECT_MESSAGE = 'Add a subject before you send.';
export const CONTENT_MESSAGE = 'Add content before you send.';
export const SENDER_MESSAGE =
    'Select a verified sender for the email of this step.';

/** The visible text of HTML, with no tags and no non-breaking spaces. */
export const htmlText = (html: string | null | undefined): string =>
    (html ?? '')
        .replace(/<[^>]*>/g, ' ')
        .replace(/&nbsp;| /g, ' ')
        .trim();

/** What stops the email from going live. Empty when it can go live. */
export function emailProblems(email: AutomationEmail | null): string[] {
    if (!email) {
        return [NO_EMAIL_MESSAGE];
    }

    const problems: string[] = [];

    if (!email.subject?.trim()) {
        problems.push(SUBJECT_MESSAGE);
    }

    if (!htmlText(email.html_content)) {
        problems.push(CONTENT_MESSAGE);
    }

    if (!email.sender?.verified) {
        problems.push(SENDER_MESSAGE);
    }

    return problems;
}

/** A part of the sent emails as a whole percent, or a dash with no send. */
export function rateOf(part: number, sent: number): string {
    if (sent <= 0) {
        return '–';
    }

    return `${Math.round((part / sent) * 100)}%`;
}

/** The sender as "Name <email>", or the email when it has no name. */
export function senderLabel(email: AutomationEmail | null): string | null {
    const sender = email?.sender;

    if (!sender) {
        return null;
    }

    return sender.name ? `${sender.name} <${sender.email}>` : sender.email;
}

/**
 * The email context of the builder. The getters read the page props each
 * time, so the nodes see the props of each reload.
 */
export function emailNodeContext(
    source: () => {
        automation: { id: number } | null;
        emails?: Record<string, AutomationEmail>;
        emailIdentities?: EmailIdentityOption[];
    },
): EmailNodeContext {
    return {
        get automationId() {
            return source().automation?.id ?? null;
        },
        get emails() {
            return source().emails ?? {};
        },
        get identities() {
            return source().emailIdentities ?? [];
        },
    };
}
