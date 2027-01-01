import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const { visit } = vi.hoisted(() => ({ visit: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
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

    it('does not open the segment when Enter or Space is pressed on Archive', async () => {
        const wrapper = mountRow();
        const archive = wrapper.get('button[aria-label="Archive segment"]');

        await archive.trigger('keydown', { key: 'Enter' });
        await archive.trigger('keydown', { key: ' ' });

        expect(visit).not.toHaveBeenCalled();
    });

    it('shows a visible focus ring on the row', () => {
        const classes = mountRow().classes();

        expect(classes).toContain('has-[a:focus-visible]:outline-2');
        expect(classes).not.toContain('focus-visible:outline-none');
    });
});
