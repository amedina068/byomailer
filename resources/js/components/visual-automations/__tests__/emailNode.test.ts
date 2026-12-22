import { describe, expect, it } from 'vitest';

import { actionNeedsValue } from '../actionSettings';
import {
    CONTENT_MESSAGE,
    EMPTY_EMAIL_STATS,
    NO_EMAIL_MESSAGE,
    SENDER_MESSAGE,
    SUBJECT_MESSAGE,
    emailNodeContext,
    emailProblems,
    htmlText,
    rateOf,
    senderLabel,
} from '../emailNode';
import type { AutomationEmail } from '../types';
import { ADDABLE_STEPS, createNode } from '../workflowDefaults';
import { clientWorkflowErrors } from '../workflowRules';

const email = (overrides: Partial<AutomationEmail> = {}): AutomationEmail => ({
    id: 7,
    node_id: 'action-1',
    subject: 'Welcome',
    preview_text: null,
    html_content: '<p>Hello</p>',
    template_slot_content: null,
    email_identity_id: 3,
    email_template_id: null,
    email_template: null,
    sender: { email: 'hi@example.com', name: 'Example', verified: true },
    stats: { ...EMPTY_EMAIL_STATS },
    ...overrides,
});

const catalogs = { lists: [], tags: [], topics: [], sequences: [] };

describe('emailProblems', () => {
    it('accepts a complete email', () => {
        expect(emailProblems(email())).toEqual([]);
    });

    it('asks for an email when the node has none', () => {
        expect(emailProblems(null)).toEqual([NO_EMAIL_MESSAGE]);
    });

    it('lists each missing part like the activation check', () => {
        expect(
            emailProblems(
                email({
                    subject: ' ',
                    html_content: '<p>&nbsp;</p>',
                    sender: null,
                }),
            ),
        ).toEqual([SUBJECT_MESSAGE, CONTENT_MESSAGE, SENDER_MESSAGE]);
    });

    it('refuses a sender that is not verified', () => {
        const unverified = email({
            sender: { email: 'hi@example.com', name: null, verified: false },
        });

        expect(emailProblems(unverified)).toEqual([SENDER_MESSAGE]);
    });
});

describe('email helpers', () => {
    it('reads the visible text of HTML', () => {
        expect(htmlText('<p>Hi&nbsp;<b>you</b></p>')).toBe('Hi  you');
        expect(htmlText(null)).toBe('');
    });

    it('gives a percent of the sent emails, or a dash with no send', () => {
        expect(rateOf(1, 3)).toBe('33%');
        expect(rateOf(0, 0)).toBe('–');
    });

    it('names the sender', () => {
        expect(senderLabel(email())).toBe('Example <hi@example.com>');
        expect(senderLabel(email({ sender: null }))).toBeNull();
    });

    it('reads the page props on each access', () => {
        const props = {
            automation: null as { id: number } | null,
            emails: {} as Record<string, AutomationEmail>,
        };
        const context = emailNodeContext(() => props);

        expect(context.automationId).toBeNull();
        expect(context.identities).toEqual([]);

        props.automation = { id: 4 };
        props.emails = { 'action-1': email() };

        expect(context.automationId).toBe(4);
        expect(context.emails['action-1'].id).toBe(7);
    });
});

describe('the send_email step in the builder', () => {
    it('is in the "Add next step" dialog as an action with no email', () => {
        const step = ADDABLE_STEPS.find(
            (option) => option.key === 'send_email',
        );
        const node = createNode(step!.type, catalogs, 'action-9', step!.data);

        expect(node).toMatchObject({
            id: 'action-9',
            type: 'action',
            data: { action_type: 'send_email', value: null },
        });
    });

    it('can be saved before the email exists', () => {
        expect(actionNeedsValue('send_email')).toBe(false);

        const errors = clientWorkflowErrors({
            nodes: [
                {
                    id: 'trigger-1',
                    type: 'trigger',
                    position: { x: 0, y: 0 },
                    data: { trigger_type: 'api' },
                },
                createNode('action', catalogs, 'action-1', {
                    action_type: 'send_email',
                    value: null,
                }),
            ],
            edges: [{ id: 'edge-1', source: 'trigger-1', target: 'action-1' }],
        });

        expect(errors).toEqual({});
    });
});
