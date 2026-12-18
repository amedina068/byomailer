import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({
        props: { auth: { timezone: 'America/Mexico_City' } },
    }),
    router: { visit: vi.fn() },
    Link: defineComponent({ template: '<a><slot /></a>' }),
}));
vi.mock('@/components/projects/ProjectQuickAssign.vue', () => ({
    default: defineComponent({ template: '<span />' }),
}));

import AdminUserRow from '@/components/admin/AdminUserRow.vue';
import ContactTable from '@/components/contacts/ContactTable.vue';
import ContactGrowthChart from '@/components/dashboard/ContactGrowthChart.vue';
import NewsletterRow from '@/components/newsletters/NewsletterRow.vue';
import TagRow from '@/components/tags/TagRow.vue';

// QA (2026-12-17): records made at the same time showed "12/17/2026" on
// Contacts and "2026-12-18" on Admin users. 03:00 UTC on Dec 18 is still
// Dec 17 in the account zone.
const createdAt = '2026-12-18T03:00:00Z';

describe('one date format in the account time zone', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it('shows the same day on Contacts, Admin users and Tags', () => {
        const contacts = mount(ContactTable, {
            props: {
                contacts: [
                    {
                        id: 1,
                        name: null,
                        email: 'a@example.com',
                        created_at: createdAt,
                    },
                ],
            },
        });
        const admin = mount(AdminUserRow, {
            props: {
                processing: false,
                user: {
                    id: 1,
                    name: 'Ana',
                    email: 'ana@example.com',
                    client_name: 'Acme',
                    role_label: null,
                    is_owner: true,
                    is_current_user: false,
                    deactivated_at: null,
                    created_at: createdAt,
                },
            },
        });
        const tag = mount(TagRow, {
            props: { tag: { id: 1, name: 'vip', created_at: createdAt } },
        });

        const cells = [
            contacts.find('td[title]'),
            admin.find('td[title]'),
            tag.find('td[title]'),
        ];

        for (const cell of cells) {
            expect(cell.text()).toBe('Dec 17, 2026');
            expect(cell.attributes('title')).toMatch(
                /^Dec 17, 2026, 9:00\sPM CST$/,
            );
        }
    });

    it('uses the shared table header style on Contacts', () => {
        const contacts = mount(ContactTable, { props: { contacts: [] } });

        expect(contacts.find('thead').classes()).toEqual(['bm-table-head']);
    });

    it('keeps the relative send time and puts the full date in a title', () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-17T12:00:00Z'));

        const row = mount(NewsletterRow, {
            props: {
                statuses: [{ value: 'sent', label: 'Sent' }],
                viewUrl: '/newsletters/7',
                projects: [],
                projectIds: [],
                syncUrl: '/newsletters/7/projects',
                newsletter: {
                    id: 7,
                    title: 'April update',
                    subject: 'April update',
                    status: 'sent',
                    sent_at: '2026-12-13T12:00:00Z',
                    metrics: {
                        total: 0,
                        sent: 0,
                        pending: 0,
                        opened: 0,
                        clicked: 0,
                        bounced: 0,
                        unsubscribed: 0,
                        complained: 0,
                        open_rate: null,
                        click_rate: null,
                        unsubscribe_rate: null,
                    },
                },
            },
        });

        const sent = row.find('span[title]');

        expect(sent.text()).toBe('· Sent 4d ago');
        expect(sent.attributes('title')).toMatch(
            /^Dec 13, 2026, 6:00\sAM CST$/,
        );
    });
});

describe('one word for the unsubscribe metric', () => {
    it('names the chart series "Unsubscribed"', () => {
        const chart = mount(ContactGrowthChart, {
            props: {
                data: [{ day: 'Thu 17', new: 1, unsubscribed: 1, net: 0 }],
            },
        });

        expect(chart.text()).toContain('Unsubscribed');
        expect(chart.text()).not.toMatch(/Unsubs\b/);
    });
});
