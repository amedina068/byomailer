import { describe, expect, it } from 'vitest';

import { describeStepDelay } from '../stepDelay';

describe('describeStepDelay', () => {
    it('describes the first step from the time a contact is added', () => {
        expect(describeStepDelay(0, 'days', 0)).toBe(
            'Sends immediately after a contact is added to the sequence.',
        );
        expect(describeStepDelay(1, 'days', 0)).toBe(
            'Sends 1 day after a contact is added to the sequence.',
        );
    });

    it('describes a later step from the previous email', () => {
        expect(describeStepDelay(0, 'hours', 2)).toBe(
            'Sends immediately after the previous email.',
        );
        expect(describeStepDelay(3, 'hours', 2)).toBe(
            'Sends 3 hours after the previous email.',
        );
    });

    it('uses days when the step has no delay type', () => {
        expect(describeStepDelay(2, null, 1)).toBe(
            'Sends 2 days after the previous email.',
        );
    });
});
