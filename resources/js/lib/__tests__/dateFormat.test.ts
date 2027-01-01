import { describe, expect, it } from 'vitest';

import {
    formatDate,
    formatDateTime,
    formatRelative,
    resolveTimeZone,
} from '../dateFormat';

// 03:00 UTC on Dec 18 is still the evening of Dec 17 in Mexico City.
const lateEvening = '2026-12-18T03:00:00Z';

describe('formatDate', () => {
    it('writes the month as a word so day and month cannot be mixed up', () => {
        expect(formatDate('2026-12-05T12:00:00Z', 'UTC')).toBe('Dec 5, 2026');
    });

    it('uses the time zone of the account for the day', () => {
        expect(formatDate(lateEvening, 'UTC')).toBe('Dec 18, 2026');
        expect(formatDate(lateEvening, 'America/Mexico_City')).toBe(
            'Dec 17, 2026',
        );
    });

    it('shows a dash for an empty or bad value', () => {
        expect(formatDate(null, 'UTC')).toBe('—');
        expect(formatDate(undefined, 'UTC')).toBe('—');
        expect(formatDate('not a date', 'UTC')).toBe('—');
        expect(formatDate(null, 'UTC', 'never')).toBe('never');
    });
});

describe('formatDateTime', () => {
    it('adds the time and the zone to the date', () => {
        expect(formatDateTime(lateEvening, 'America/Mexico_City')).toMatch(
            /^Dec 17, 2026, 9:00\sPM CST$/,
        );
        expect(formatDateTime(lateEvening, 'UTC')).toMatch(
            /^Dec 18, 2026, 3:00\sAM UTC$/,
        );
    });

    it('adds the seconds when asked', () => {
        expect(
            formatDateTime('2026-12-18T03:00:05Z', 'UTC', '—', true),
        ).toMatch(/^Dec 18, 2026, 3:00:05\sAM UTC$/);
    });

    it('shows a dash for an empty value', () => {
        expect(formatDateTime(null, 'UTC')).toBe('—');
    });
});

describe('formatRelative', () => {
    const now = Date.parse('2026-12-17T12:00:00Z');

    it('shows short relative times for recent past and future values', () => {
        expect(formatRelative('2026-12-17T11:59:50Z', 'UTC', { now })).toBe(
            'just now',
        );
        expect(formatRelative('2026-12-17T11:41:00Z', 'UTC', { now })).toBe(
            '19m ago',
        );
        expect(formatRelative('2026-12-17T09:00:00Z', 'UTC', { now })).toBe(
            '3h ago',
        );
        expect(formatRelative('2026-12-13T12:00:00Z', 'UTC', { now })).toBe(
            '4d ago',
        );
        expect(formatRelative('2026-12-17T15:00:00Z', 'UTC', { now })).toBe(
            'in 3h',
        );
    });

    it('falls back to the full date after 30 days', () => {
        expect(
            formatRelative('2026-10-01T03:00:00Z', 'America/Mexico_City', {
                now,
            }),
        ).toBe('Sep 30, 2026');
    });

    it('uses the empty label for no value', () => {
        expect(formatRelative(null, 'UTC', { now })).toBe('never');
        expect(formatRelative(null, 'UTC', { now, emptyLabel: '—' })).toBe('—');
    });
});

describe('resolveTimeZone', () => {
    it('keeps a valid zone and drops an unknown one', () => {
        expect(resolveTimeZone('America/Mexico_City')).toBe(
            'America/Mexico_City',
        );
        expect(resolveTimeZone('Mars/Olympus_Mons')).toBeUndefined();
        expect(resolveTimeZone(null)).toBeUndefined();
    });
});
