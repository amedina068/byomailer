import { describe, expect, it, vi } from 'vitest';

const page = vi.hoisted(() => ({
    props: { auth: { timezone: 'America/Mexico_City' as string | null } },
}));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
}));

import { useDateFormat } from '../useDateFormat';

describe('useDateFormat', () => {
    it('formats in the time zone of the account', () => {
        const { formatDate, formatDateTime } = useDateFormat();

        expect(formatDate('2026-12-18T03:00:00Z')).toBe('Dec 17, 2026');
        expect(formatDateTime('2026-12-18T03:00:00Z')).toMatch(
            /^Dec 17, 2026, 9:00\sPM CST$/,
        );
    });

    it('falls back to the browser zone when the account zone is not valid', () => {
        page.props.auth.timezone = 'Not/AZone';
        const { timeZone, formatDate } = useDateFormat();

        expect(timeZone.value).toBeUndefined();
        expect(formatDate('2026-12-17T12:00:00Z')).toMatch(/^Dec 1[78], 2026$/);

        page.props.auth.timezone = 'America/Mexico_City';
    });
});
