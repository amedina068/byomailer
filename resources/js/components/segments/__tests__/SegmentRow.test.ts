import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { auth: { timezone: 'UTC' } } }),
    Link: defineComponent({
        props: ['href'],
        template: '<a :href="href"><slot /></a>',
    }),
    router: { visit },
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
    it('has a link to the segment for the keyboard', () => {
        const wrapper = mountRow();

        expect(wrapper.get('a').attributes('href')).toBe('/segments/7');
    });

    it('shows a visible focus ring on the row of the focused name link', () => {
        const classes = mountRow().classes();

        expect(classes).toContain('has-[a:focus-visible]:outline-2');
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
