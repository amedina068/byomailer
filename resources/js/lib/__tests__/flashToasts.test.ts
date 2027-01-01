import { afterEach, describe, expect, it, vi } from 'vitest';

import { VIEW_ONLY_MESSAGE } from '@/composables/useAccessLevel';
import { toast, useToast } from '@/composables/useToast';

import {
    type FinishedVisit,
    flashToasts,
    visitRefreshedFlash,
} from '../flashToasts';

const visit = (overrides: Partial<FinishedVisit> = {}): FinishedVisit => ({
    cancelled: false,
    interrupted: false,
    only: [],
    except: [],
    method: 'get',
    url: new URL('https://byomailer.test/newsletters'),
    ...overrides,
});

describe('visitRefreshedFlash', () => {
    it('is true for a full visit', () => {
        expect(visitRefreshedFlash(visit())).toBe(true);
    });

    it('is false for a cancelled or an interrupted visit', () => {
        expect(visitRefreshedFlash(visit({ cancelled: true }))).toBe(false);
        expect(visitRefreshedFlash(visit({ interrupted: true }))).toBe(false);
    });

    it('is false for a partial reload that does not ask for flash', () => {
        expect(visitRefreshedFlash(visit({ only: ['contacts'] }))).toBe(false);
    });

    it('is true for a partial reload that asks for flash', () => {
        expect(visitRefreshedFlash(visit({ only: ['flash'] }))).toBe(true);
        expect(visitRefreshedFlash(visit({ only: ['step', 'flash'] }))).toBe(
            true,
        );
    });

    it('is false when the visit excludes flash', () => {
        expect(visitRefreshedFlash(visit({ except: ['flash'] }))).toBe(false);
    });
});

describe('flashToasts', () => {
    it('shows the view-only message after a refused save of a viewer', () => {
        expect(
            flashToasts(
                visit({
                    method: 'patch',
                    url: new URL(
                        'https://byomailer.test/newsletters/5/content',
                    ),
                }),
                { error: VIEW_ONLY_MESSAGE },
            ),
        ).toEqual([{ variant: 'error', message: VIEW_ONLY_MESSAGE }]);
    });

    it('returns a success toast and an error toast', () => {
        expect(
            flashToasts(visit(), {
                success: 'Saved.',
                error: 'SES rejected the message.',
            }),
        ).toEqual([
            { variant: 'success', message: 'Saved.' },
            { variant: 'error', message: 'SES rejected the message.' },
        ]);
    });

    it('returns only the error toast when the flash has no success message', () => {
        expect(
            flashToasts(visit({ only: ['flash'] }), {
                success: null,
                error: 'Please select a sender before sending a test email.',
            }),
        ).toEqual([
            {
                variant: 'error',
                message: 'Please select a sender before sending a test email.',
            },
        ]);
    });

    it('keeps the full text of a test send with conditional sections', () => {
        const success =
            'Test sent to ann@example.com. 2 of 3 conditional sections are hidden in this test, because your contact record does not match them.';
        const error =
            'Failed to send test email. The error is in the subject. Liquid error on line 1. Correct the content and send again.';

        expect(flashToasts(visit(), { success, error })).toEqual([
            { variant: 'success', message: success },
            { variant: 'error', message: error },
        ]);
    });

    it.each(['/newsletters/7/test-mail', '/sequences/2/steps/5/test-mail'])(
        'shows the test-send success toast for 8 seconds (%s)',
        (path) => {
            const testSend = visit({
                method: 'post',
                url: new URL(`https://byomailer.test${path}`),
                only: ['flash'],
            });

            expect(
                flashToasts(testSend, {
                    success: 'Test email sent to ann@example.com',
                    error: 'Failed.',
                }),
            ).toEqual([
                {
                    variant: 'success',
                    message: 'Test email sent to ann@example.com',
                    duration: 8000,
                },
                { variant: 'error', message: 'Failed.' },
            ]);
        },
    );

    it('keeps the default duration for every other flash', () => {
        const save = visit({
            method: 'post',
            url: new URL('https://byomailer.test/newsletters/7'),
        });

        expect(flashToasts(save, { success: 'Saved.' })).toEqual([
            { variant: 'success', message: 'Saved.' },
        ]);
    });

    describe('on screen', () => {
        afterEach(() => {
            vi.useRealTimers();
            useToast().toasts.value = [];
        });

        it('keeps the test-send success for 8000 ms and another flash for 4000 ms', () => {
            vi.useFakeTimers();
            const shown = [
                ...flashToasts(
                    visit({
                        method: 'post',
                        url: new URL(
                            'https://byomailer.test/newsletters/7/test-mail',
                        ),
                    }),
                    { success: 'Test email sent to ann@example.com' },
                ),
                ...flashToasts(visit(), { success: 'Saved.' }),
            ];

            for (const { variant, message, duration } of shown) {
                toast[variant](message, duration);
            }

            const messages = (): string[] =>
                useToast().toasts.value.map((item) => item.message);

            vi.advanceTimersByTime(3999);
            expect(messages()).toEqual([
                'Test email sent to ann@example.com',
                'Saved.',
            ]);

            vi.advanceTimersByTime(1);
            expect(messages()).toEqual(['Test email sent to ann@example.com']);

            vi.advanceTimersByTime(3999);
            expect(messages()).toEqual(['Test email sent to ann@example.com']);

            vi.advanceTimersByTime(1);
            expect(messages()).toEqual([]);
        });
    });

    it('returns nothing when the flash is empty or missing', () => {
        expect(flashToasts(visit(), { success: null, error: null })).toEqual(
            [],
        );
        expect(flashToasts(visit(), undefined)).toEqual([]);
    });

    it('does not repeat an old flash after a partial reload without flash', () => {
        expect(
            flashToasts(visit({ only: ['contacts'] }), {
                success: 'Saved.',
                error: 'Failed.',
            }),
        ).toEqual([]);
    });

    it('does not repeat an old flash after a cancelled visit', () => {
        expect(
            flashToasts(visit({ cancelled: true }), { error: 'Failed.' }),
        ).toEqual([]);
    });
});
