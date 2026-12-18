import { describe, expect, it } from 'vitest';

import { actionNeedsValue, actionSettingErrors } from '../actionSettings';
import { optionsFor, targetKind } from '../workflowDefaults';
import type { Workflow } from '../workflowGraph';
import { clientWorkflowErrors } from '../workflowRules';

const action = (id: string, data: Record<string, unknown>) => ({
    id,
    type: 'action',
    position: { x: 0, y: 0 },
    data,
});

describe('actionNeedsValue', () => {
    it('needs no record for webhook, set_attribute, exit and unsubscribe', () => {
        expect(actionNeedsValue('webhook')).toBe(false);
        expect(actionNeedsValue('set_attribute')).toBe(false);
        expect(actionNeedsValue('exit_automation')).toBe(false);
        expect(actionNeedsValue('unsubscribe_contact')).toBe(false);
        expect(actionNeedsValue('remove_from_sequence')).toBe(true);
        expect(actionNeedsValue('start_automation')).toBe(true);
    });
});

describe('targets of the new actions', () => {
    it('picks a sequence or another automation', () => {
        const automations = [{ id: 4, name: 'Onboarding', status: 'live' }];
        const sequences = [{ id: 9, name: 'Welcome' }];
        const catalogs = { lists: [], tags: [], topics: [], sequences };

        expect(targetKind('remove_from_sequence')).toBe('sequence');
        expect(targetKind('start_automation')).toBe('automation');
        expect(optionsFor('start_automation', catalogs)).toEqual([]);
        expect(
            optionsFor('start_automation', { ...catalogs, automations }),
        ).toEqual(automations);
        expect(optionsFor('remove_from_sequence', catalogs)).toEqual(sequences);
    });
});

describe('actionSettingErrors', () => {
    it('accepts an https webhook address', () => {
        expect(
            actionSettingErrors({
                action_type: 'webhook',
                url: 'https://hooks.example.com/in',
            }),
        ).toEqual({});
    });

    it.each([
        [undefined, 'Enter the https address of the webhook.'],
        ['   ', 'Enter the https address of the webhook.'],
        [
            'http://hooks.example.com/in',
            'Enter an address that starts with https://.',
        ],
        ['hooks.example.com', 'Enter an address that starts with https://.'],
        [`https://a.com/${'x'.repeat(2048)}`, 'Enter at most 2048 characters.'],
    ])('rejects the webhook address %s', (url, message) => {
        expect(actionSettingErrors({ action_type: 'webhook', url })).toEqual({
            url: message,
        });
    });

    it('accepts an attribute and a value', () => {
        expect(
            actionSettingErrors({
                action_type: 'set_attribute',
                attribute_key: 'plan',
                attribute_value: 'pro',
            }),
        ).toEqual({});
    });

    it('rejects a missing, reserved or long attribute', () => {
        expect(actionSettingErrors({ action_type: 'set_attribute' })).toEqual({
            attribute_key: 'Enter the name of the attribute.',
            attribute_value: 'Enter the value of the attribute.',
        });
        expect(
            actionSettingErrors({
                action_type: 'set_attribute',
                attribute_key: 'Email',
                attribute_value: 'x'.repeat(256),
            }),
        ).toEqual({
            attribute_key:
                'The attribute name "Email" is reserved. Use another name.',
            attribute_value: 'Enter at most 255 characters.',
        });
    });

    it('has no settings for the other actions', () => {
        expect(actionSettingErrors({ action_type: 'exit_automation' })).toEqual(
            {},
        );
    });
});

describe('clientWorkflowErrors with the new actions', () => {
    it('puts each setting error on the key of the server', () => {
        const workflow: Workflow = {
            nodes: [
                {
                    id: 't',
                    type: 'trigger',
                    position: { x: 0, y: 0 },
                    data: {},
                },
                action('w', { action_type: 'webhook', value: null }),
                action('s', { action_type: 'set_attribute', value: null }),
                action('x', { action_type: 'exit_automation', value: null }),
                action('r', {
                    action_type: 'remove_from_sequence',
                    value: null,
                }),
                action('a', { action_type: 'start_automation', value: null }),
            ],
            edges: [],
        };

        expect(clientWorkflowErrors(workflow)).toEqual({
            'workflow.nodes.1.data.url':
                'Enter the https address of the webhook.',
            'workflow.nodes.2.data.attribute_key':
                'Enter the name of the attribute.',
            'workflow.nodes.2.data.attribute_value':
                'Enter the value of the attribute.',
            'workflow.nodes.4.data.value': 'Select a target for this step.',
            'workflow.nodes.5.data.value': 'Select a target for this step.',
        });
    });
});
