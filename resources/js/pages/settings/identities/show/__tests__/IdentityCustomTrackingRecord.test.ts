import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('axios', () => ({
    default: {
        put: vi.fn(),
        post: vi.fn().mockResolvedValue({ data: { verified: false } }),
        isAxiosError: () => false,
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    router: { reload: vi.fn() },
}));

import IdentityCustomTrackingSection from '../IdentityCustomTrackingSection.vue';

const cname = { customTrackingCnameTarget: 'r.eu-west-1.awstrack.me' };
const proxy = { customTrackingARecordIp: '203.0.113.10' };

const render = (props: Record<string, unknown>) =>
    mount(IdentityCustomTrackingSection, {
        props: {
            identityId: 1,
            customTrackingDomain: 'go.example.com',
            ...props,
        },
    });

describe('DNS record of the custom tracking domain', () => {
    it('shows the CNAME record and the Cloudflare proxy', () => {
        const text = render(cname).text();

        expect(text).toContain('CNAME');
        expect(text).toContain('r.eu-west-1.awstrack.me');
        expect(text).toContain('orange cloud');
        expect(text).toContain('firewall');
        expect(text).not.toContain('A record');
    });

    it('also shows the A record when the install has a tracking proxy', () => {
        const text = render({ ...cname, ...proxy }).text();

        expect(text).toContain('r.eu-west-1.awstrack.me');
        expect(text).toContain('Without Cloudflare');
        expect(text).toContain('203.0.113.10');
    });

    it('shows only the A record when the region is not known', () => {
        const text = render(proxy).text();

        expect(text).toContain('203.0.113.10');
        expect(text).not.toContain('CNAME');
        expect(text).not.toContain('Without Cloudflare');
    });

    it('says that the domain is not active yet', async () => {
        const wrapper = render(cname);

        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Check status')!
            .trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('The domain does not reach AWS yet');
    });
});
