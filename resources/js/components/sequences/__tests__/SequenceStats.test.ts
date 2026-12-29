import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

import DeferredNumber from '../DeferredNumber.vue';
import SequenceMailMetrics from '../SequenceMailMetrics.vue';
import SequenceStatCards from '../SequenceStatCards.vue';
import SequenceStepStats from '../SequenceStepStats.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

const totals = { contacts: 1500, completed: 0, unsubscribed: 2, clicked: 30 };

const metrics = {
    total: 1600,
    sent: 1500,
    delivered: 1480,
    pending: 100,
    skipped: 0,
    opened: 740,
    bounced: 3,
    unsubscribed: 2,
    complained: 0,
    delivery_rate: 98.7,
    open_rate: 49.3,
    unsubscribe_rate: 0.1,
};

describe('DeferredNumber', () => {
    it('shows a skeleton only while the value is not loaded', () => {
        expect(
            mount(DeferredNumber, { props: { value: undefined } })
                .find('.animate-pulse')
                .exists(),
        ).toBe(true);

        const zero = mount(DeferredNumber, { props: { value: 0 } });
        expect(zero.find('.animate-pulse').exists()).toBe(false);
        expect(zero.text()).toBe('0');
    });

    it('shows a dash for a rate that does not exist', () => {
        const wrapper = mount(DeferredNumber, {
            props: { value: null, percent: true },
        });

        expect(wrapper.text()).toBe('—');
        expect(wrapper.find('.animate-pulse').exists()).toBe(false);
    });
});

describe('SequenceStatCards', () => {
    it('keeps the labels and the links while the totals load', async () => {
        const wrapper = mount(SequenceStatCards, { props: { sequenceId: 7 } });

        expect(wrapper.attributes('aria-busy')).toBe('true');
        expect(wrapper.findAll('.animate-pulse')).toHaveLength(4);
        expect(wrapper.text()).toContain('Contacts in sequence');
        expect(
            wrapper.findAll('a').map((link) => link.attributes('href')),
        ).toEqual([
            '/sequences/7/contacts',
            '/sequences/7/contacts?filter=completed',
            '/sequences/7/contacts?filter=unsubscribed',
            '/sequences/7/contacts?filter=clicked',
        ]);

        await wrapper.setProps({ totals });

        expect(wrapper.attributes('aria-busy')).toBe('false');
        expect(wrapper.find('.animate-pulse').exists()).toBe(false);
        expect(wrapper.text()).toContain((1500).toLocaleString());
    });
});

describe('SequenceMailMetrics', () => {
    it('shows skeletons first and the counts and rates after', async () => {
        const wrapper = mount(SequenceMailMetrics);

        expect(wrapper.findAll('.animate-pulse')).toHaveLength(10);
        expect(wrapper.text()).toContain('Deliverability');

        await wrapper.setProps({ metrics });

        expect(wrapper.find('.animate-pulse').exists()).toBe(false);
        expect(wrapper.text()).toContain(`${(1600).toLocaleString()} total`);
        expect(wrapper.text()).toContain('98.7%');
        expect(wrapper.text()).toContain('49.3%');
    });
});

describe('SequenceStepStats', () => {
    it('shows skeletons first and the counts after', async () => {
        const wrapper = mount(SequenceStepStats);

        expect(wrapper.findAll('.animate-pulse')).toHaveLength(6);

        await wrapper.setProps({ metrics });

        expect(wrapper.find('.animate-pulse').exists()).toBe(false);
        expect(wrapper.text().replace(/\s+/g, ' ')).toContain(
            'Opened 740(49.3%)',
        );
        expect(wrapper.text()).not.toContain('Complained');
    });

    it('shows the complaints only when there are some', () => {
        const wrapper = mount(SequenceStepStats, {
            props: { metrics: { ...metrics, complained: 4 } },
        });

        expect(wrapper.text()).toContain('Complained');
    });
});
