import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';

import SkipLink from '@/components/SkipLink.vue';

afterEach(() => {
    document.body.innerHTML = '';
});

describe('SkipLink', () => {
    it('points to the main content', () => {
        const link = mount(SkipLink).get('a');

        expect(link.text()).toBe('Skip to main content');
        expect(link.attributes('href')).toBe('#main-content');
    });

    it('is hidden until it gets focus', () => {
        const classes = mount(SkipLink).get('a').classes();

        expect(classes).toContain('sr-only');
        expect(classes).toContain('focus:not-sr-only');
    });

    it('moves the focus to the main content', async () => {
        const main = document.createElement('main');
        main.id = 'main-content';
        main.tabIndex = -1;
        document.body.appendChild(main);

        const wrapper = mount(SkipLink, { attachTo: document.body });
        await wrapper.get('a').trigger('click');

        expect(document.activeElement).toBe(main);
        wrapper.unmount();
    });
});
