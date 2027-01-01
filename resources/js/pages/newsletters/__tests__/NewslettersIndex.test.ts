import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

const page = vi.hoisted(() => ({
    props: { auth: { user: { role: 'editor' } } },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ template: '<span />' }),
    Link: defineComponent({
        props: ['href', 'method', 'as'],
        template:
            '<component :is="as ?? \'a\'" :href="href" :data-method="method"><slot /></component>',
    }),
    router: { visit: vi.fn() },
    usePage: () => page,
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: defineComponent({ template: '<main><slot /></main>' }),
}));
vi.mock('@/components/SesPermissionBanner.vue', () => ({
    default: defineComponent({ template: '<div />' }),
}));
vi.mock('@/components/projects/ProjectFilterDropdown.vue', () => ({
    default: defineComponent({ template: '<div />' }),
}));

import type { NewsletterMetrics } from '@/components/newsletters/NewsletterRow.vue';

import NewslettersIndex from '../Index.vue';

const newsletter = (id: number, title: string, status: string) => ({
    id,
    title,
    subject: `Subject ${id}`,
    status,
    scheduled_at: null,
    sent_at: null,
    ab_test_enabled: false,
    project_ids: [],
});

const mountIndex = (metrics?: Record<number, NewsletterMetrics>) =>
    mount(NewslettersIndex, {
        props: {
            newsletters: [
                newsletter(2, 'May update', 'sent'),
                newsletter(1, 'April update', 'draft'),
            ],
            newsletterStatuses: [
                { value: 'draft', label: 'Draft' },
                { value: 'sent', label: 'Sent' },
            ],
            projects: [],
            missingPermissions: [],
            metrics,
        },
    });

describe('Newsletters index page', () => {
    beforeEach(() => {
        window.history.replaceState({}, '', '/newsletters');
        page.props.auth.user = { role: 'editor' };
    });

    it('opens an empty editor with a link, which makes no draft', () => {
        const link = mountIndex().get('a[href="/newsletters/create"]');

        expect(link.text()).toBe('New newsletter');
        expect(link.attributes('data-method')).toBeUndefined();
    });

    it('shows no button that makes a draft to a viewer', async () => {
        page.props.auth.user = { role: 'viewer' };
        const wrapper = mountIndex();

        expect(wrapper.text()).not.toContain('New newsletter');

        await wrapper.setProps({ newsletters: [] });

        expect(wrapper.text()).toContain('No newsletters yet.');
        expect(wrapper.text()).not.toContain('Create newsletter');
        expect(wrapper.find('[data-method="post"]').exists()).toBe(false);
    });

    it('shows the list with placeholders while the metrics load', () => {
        const rows = mountIndex().findAll('tbody tr');

        expect(rows).toHaveLength(2);
        expect(rows[0].text()).toContain('May update');
        expect(rows[0].text()).toContain('Sent');
        expect(rows[0].findAll('.animate-pulse')).toHaveLength(5);
    });

    it('filters the list while the metrics load', async () => {
        const wrapper = mountIndex();

        await wrapper.findAll('button[aria-pressed]')[1].trigger('click');

        expect(wrapper.findAll('tbody tr')).toHaveLength(1);
        expect(wrapper.find('tbody').text()).toContain('April update');
    });

    it('puts the metrics in the row of their newsletter', () => {
        const wrapper = mountIndex({
            2: {
                total: 90,
                sent: 80,
                open_rate: 12.5,
                click_rate: 2.5,
                unsubscribe_rate: 0,
            },
        });
        const [may, april] = wrapper
            .findAll('tbody tr')
            .map((row) => row.findAll('td').slice(2, 7))
            .map((cells) => cells.map((cell) => cell.text()));

        expect(may).toEqual(['90', '80', '12.5%', '2.5%', '0%']);
        // A newsletter that is new since the metrics loaded has no mails yet.
        expect(april).toEqual(['0', '0', '—', '—', '—']);
        expect(wrapper.find('.animate-pulse').exists()).toBe(false);
    });
});
