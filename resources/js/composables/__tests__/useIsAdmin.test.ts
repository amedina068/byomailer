import { describe, expect, it, vi } from 'vitest';

const page = vi.hoisted(() => ({
    props: { auth: { user: null as { role: string } | null } },
}));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

import { useIsAdmin } from '../useIsAdmin';

describe('useIsAdmin', () => {
    it('is true for an admin', () => {
        page.props.auth.user = { role: 'admin' };

        expect(useIsAdmin().value).toBe(true);
    });

    it.each(['editor', 'viewer', 'invited'])('is false for a %s', (role) => {
        page.props.auth.user = { role };

        expect(useIsAdmin().value).toBe(false);
    });

    it('is false for a guest', () => {
        page.props.auth.user = null;

        expect(useIsAdmin().value).toBe(false);
    });
});
