import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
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
vi.mock('@/components/projects/ProjectQuickAssign.vue', () => ({
    default: defineComponent({
        template: '<button type="button" data-test="assign">Assign</button>',
    }),
}));

import NewsletterRow, { type NewsletterMetrics } from '../NewsletterRow.vue';

const noMetrics = {
    total: 0,
    sent: 0,
    open_rate: null,
    click_rate: null,
    unsubscribe_rate: null,
};

const mountRow = (
    status = 'draft',
    metrics: NewsletterMetrics | undefined = noMetrics,
) =>
    mount(NewsletterRow, {
        attachTo: document.body,
        props: {
            statuses: [
                { value: 'draft', label: 'Draft' },
                { value: 'ab_testing', label: 'A/B testing' },
            ],
            viewUrl: '/newsletters/7',
            projects: [{ id: 1, name: 'Launch' }],
            projectIds: [],
            syncUrl: '/newsletters/7/projects',
            newsletter: {
                id: 7,
                title: 'April update',
                subject: 'April update',
                status,
                metrics,
            },
        },
    });

describe('Newsletter row', () => {
    beforeEach(() => {
        visit.mockReset();
    });

    it('has a link to the newsletter for the keyboard', () => {
        const wrapper = mountRow();

        expect(wrapper.get('a').attributes('href')).toBe('/newsletters/7');
    });

    it('does not open the newsletter when Enter is pressed on a nested control', async () => {
        const wrapper = mountRow();

        await wrapper
            .find('[data-test="assign"]')
            .trigger('keydown', { key: 'Enter' });
        await wrapper
            .find('[data-test="assign"]')
            .trigger('keydown', { key: ' ' });

        expect(visit).not.toHaveBeenCalled();
    });

    it('shows a visible focus style on the row', () => {
        const row = mountRow().find('tr');

        expect(row.classes()).toContain('has-[a:focus-visible]:outline-2');
    });

    it('shows the status label that the server sends', () => {
        expect(mountRow('ab_testing').text()).toContain('A/B testing');
    });

    it('shows the metrics in the order of the table header', () => {
        const wrapper = mountRow('draft', {
            total: 1200,
            sent: 1100,
            open_rate: 41.5,
            click_rate: 7.2,
            unsubscribe_rate: null,
        });

        expect(
            wrapper
                .findAll('td')
                .slice(2, 7)
                .map((cell) => cell.text()),
        ).toEqual([
            (1200).toLocaleString(),
            (1100).toLocaleString(),
            '41.5%',
            '7.2%',
            '—',
        ]);
        expect(wrapper.find('.animate-pulse').exists()).toBe(false);
    });
});
