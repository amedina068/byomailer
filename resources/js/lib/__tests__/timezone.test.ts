import { describe, expect, it } from 'vitest';

import { formatTimezoneLabel } from '../timezone';

describe('formatTimezoneLabel', () => {
    it('names UTC one time, with no offset', () => {
        expect(formatTimezoneLabel('UTC')).toBe('UTC');
    });

    it('gives the zone name and then its offset', () => {
        // Mexico City has no daylight saving time since 2022.
        expect(formatTimezoneLabel('America/Mexico_City')).toBe(
            'America/Mexico_City (UTC-06:00)',
        );
        expect(formatTimezoneLabel('Asia/Kolkata')).toBe(
            'Asia/Kolkata (UTC+05:30)',
        );
    });

    it('never shows a negative zero offset', () => {
        expect(formatTimezoneLabel('Africa/Abidjan')).toBe(
            'Africa/Abidjan (UTC+00:00)',
        );
    });
});
