import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@/routes/documentation/guides', () => ({
    emailTemplates: {
        url: () => '/documentation/guides/email-templates',
    },
}));

import ContentError from '../ContentError.vue';

const LIQUID_ERROR =
    'The email content is not valid Liquid. A {% if %} tag has no closing {% endif %} tag.';

describe('ContentError', () => {
    it('shows a Liquid error with a link to the Liquid guide', () => {
        const wrapper = mount(ContentError, {
            props: { message: LIQUID_ERROR },
        });

        expect(wrapper.text()).toContain(LIQUID_ERROR);
        const link = wrapper.find('a');
        expect(link.text()).toContain('Learn about Liquid');
        expect(link.attributes('href')).toBe(
            '/documentation/guides/email-templates#liquid',
        );
        expect(link.attributes('target')).toBe('_blank');
    });

    it('shows other errors with no link', () => {
        const wrapper = mount(ContentError, {
            props: { message: 'The subject field is required.' },
        });

        expect(wrapper.text()).toContain('The subject field is required.');
        expect(wrapper.find('a').exists()).toBe(false);
    });

    it('shows nothing when there is no error', () => {
        const wrapper = mount(ContentError, { props: {} });

        expect(wrapper.text()).toBe('');
        expect(wrapper.find('a').exists()).toBe(false);
    });

    it('gives the message the error id of its field', () => {
        const wrapper = mount(ContentError, {
            props: { message: LIQUID_ERROR, field: 'subject' },
        });

        expect(wrapper.find('#subject-error').text()).toBe(LIQUID_ERROR);
        expect(wrapper.find('[role="alert"]').exists()).toBe(true);
    });
});
