import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth: { timezone: 'UTC' } } }),
    router: { visit },
    Link: defineComponent({
        props: { href: String },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
}));

import SegmentRow from '../SegmentRow.vue';

const mountRow = () =>
    mount(SegmentRow, {
        props: {
            segment: {
                id: 7,
                name: 'VIPs',
                description: null,
                filters: [],
            },
            count: 12,
            viewUrl: '/segments/7',
        },
    });

afterEach(() => {
    visit.mockClear();
});

describe('SegmentRow keyboard', () => {
    it('opens the segment from a link on its name', () => {
        const link = mountRow().get('a');

        expect(link.attributes('href')).toBe('/segments/7');
        expect(link.text()).toBe('VIPs');
    });

    it('shows a visible focus ring on the name link', () => {
        const classes = mountRow().get('a').classes();

        expect(classes).toContain('focus-visible:outline-2');
        expect(classes).not.toContain('focus-visible:outline-none');
    });

    it('has no focusable control inside another control', () => {
        const row = mountRow();

        expect(row.attributes('tabindex')).toBeUndefined();
        expect(row.attributes('role')).toBeUndefined();
    });
});

describe('SegmentRow mouse', () => {
    it('opens the segment when the row is clicked', async () => {
        await mountRow().get('td').trigger('click');

        expect(visit).toHaveBeenCalledWith('/segments/7');
    });

    it('lets the name link do the visit alone', async () => {
        await mountRow().get('a').trigger('click');

        expect(visit).not.toHaveBeenCalled();
    });

    it('does not open the segment when Archive is clicked', async () => {
        await mountRow()
            .get('button[aria-label="Archive segment"]')
            .trigger('click');

        expect(visit).not.toHaveBeenCalled();
    });
});
