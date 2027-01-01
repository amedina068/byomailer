import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

import ReentryPanel from '../ReentryPanel.vue';
import type { ReentryMode } from '../types';

const mountPanel = (
    reentry: ReentryMode,
    waitDays: number | null,
    extra: Record<string, unknown> = {},
) => {
    const wrapper = mount(ReentryPanel, {
        props: {
            reentry,
            waitDays,
            'onUpdate:reentry': (value: ReentryMode) =>
                wrapper.setProps({ reentry: value }),
            'onUpdate:waitDays': (value: number | null) =>
                wrapper.setProps({ waitDays: value }),
            ...extra,
        },
    });

    return wrapper;
};

describe('ReentryPanel', () => {
    it('hides the wait for "Only one time"', () => {
        const wrapper = mountPanel('never', null);

        expect(wrapper.find('#reentry-wait-days').exists()).toBe(false);
        expect(wrapper.text()).toContain(
            'A contact enters this automation one time only.',
        );
    });

    it('shows the wait at 0 days when the contact can enter again', async () => {
        const wrapper = mountPanel('never', null);

        await wrapper.find('select').setValue('after_exit');

        expect(wrapper.props('reentry')).toBe('after_exit');
        expect(wrapper.props('waitDays')).toBe(0);
        expect(
            (wrapper.find('#reentry-wait-days').element as HTMLInputElement)
                .value,
        ).toBe('0');
        expect(wrapper.text()).toContain('as soon as the earlier run ends');
    });

    it('keeps the number of days that the user enters', async () => {
        const wrapper = mountPanel('after_exit', 0);

        await wrapper.find('#reentry-wait-days').setValue('30');

        expect(wrapper.props('waitDays')).toBe(30);
        expect(wrapper.text()).toContain('30 days after the earlier run ends');
    });

    it('clears the wait when the user selects "Only one time"', async () => {
        const wrapper = mountPanel('after_exit', 14);

        await wrapper.find('select').setValue('never');

        expect(wrapper.props('waitDays')).toBeNull();
    });

    it('is read-only when the automation is live', () => {
        const wrapper = mountPanel('after_exit', 7, { disabled: true });

        expect(wrapper.find('fieldset').attributes('disabled')).toBeDefined();
    });

    it('shows the server errors', () => {
        const wrapper = mountPanel('after_exit', 400, {
            errors: {
                reentry_wait_days: 'Enter a wait time from 0 to 365 days.',
            },
        });

        expect(wrapper.text()).toContain(
            'Enter a wait time from 0 to 365 days.',
        );
    });
});
