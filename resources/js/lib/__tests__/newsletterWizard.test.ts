import { describe, expect, it } from 'vitest';

import {
    newsletterWizardBreadcrumbs,
    newsletterWizardTitle,
} from '../newsletterWizard';

const blankDraft = { id: 7, subject: '', html_content: '' };

describe('newsletterWizardTitle', () => {
    it('says "Create newsletter" for a new draft with no content', () => {
        expect(newsletterWizardTitle(blankDraft)).toBe('Create newsletter');
        expect(newsletterWizardTitle(null)).toBe('Create newsletter');
    });

    it('says "Edit newsletter" when the draft has a saved subject or content', () => {
        expect(newsletterWizardTitle({ ...blankDraft, subject: 'Hi' })).toBe(
            'Edit newsletter',
        );
        expect(
            newsletterWizardTitle({ ...blankDraft, html_content: '<p>Hi</p>' }),
        ).toBe('Edit newsletter');
    });
});

describe('newsletterWizardBreadcrumbs', () => {
    it('links the second crumb to the content step of the newsletter', () => {
        expect(
            newsletterWizardBreadcrumbs({ ...blankDraft, subject: 'Hi' }),
        ).toEqual([
            { title: 'Newsletters', href: '/newsletters' },
            { title: 'Edit newsletter', href: '/newsletters/7/content' },
        ]);
    });
});
