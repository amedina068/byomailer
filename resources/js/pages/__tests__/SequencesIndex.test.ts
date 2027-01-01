import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ template: '<span />' }),
    Link: defineComponent({ template: '<a><slot /></a>' }),
}));
vi.mock('@/layouts/AppLayout.vue', () => ({
    default: defineComponent({ template: '<main><slot /></main>' }),
}));

import SequencesIndex from '../sequences/Index.vue';

const sequence = (id: number, name: string) => ({
    id,
    name,
    status: 'live',
    steps_count: 2,
    created_at: '2026-12-01T00:00:00Z',
    project_ids: [],
});

const mountPage = () =>
    mount(SequencesIndex, {
        props: {
            sequences: [sequence(1, 'Welcome'), sequence(2, 'Onboarding')],
            sequenceStatuses: [{ value: 'live', label: 'Live' }],
            projects: [],
            missingPermissions: [],
        },
        global: {
            stubs: {
                SequenceCard: { template: '<article class="card" />' },
                ProjectFilterDropdown: true,
                SesPermissionBanner: true,
            },
        },
    });

describe('Sequences index', () => {
    it('puts each sequence card in a list item', () => {
        const list = mountPage().get('[role="list"]');
        const children = list.element.children;

        expect(children).toHaveLength(2);
        for (const child of Array.from(children)) {
            expect(
                child.tagName === 'LI' ||
                    child.getAttribute('role') === 'listitem',
            ).toBe(true);
            expect(child.querySelector('.card')).not.toBeNull();
        }
    });

    it('gives the search field a name', () => {
        const search = mountPage().get('input[type="search"]');

        expect(search.attributes('aria-label')).toBe('Search sequences');
    });
});
