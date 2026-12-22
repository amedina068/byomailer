import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => ({ props: { linkNames: ['black-friday', 'hero-cta'] } }),
}));

vi.mock('@vue-flow/core', () => ({
    Handle: defineComponent({ name: 'Handle', template: '<span />' }),
    Position: { Bottom: 'bottom' },
}));

import { builderKey, type BuilderContext } from '../builderContext';
import { LINK_NAME_MESSAGE, linkTriggerErrors } from '../linkTrigger';
import TriggerNode from '../nodes/TriggerNode.vue';
import { clientWorkflowErrors } from '../workflowRules';

const mountNode = (data: Record<string, unknown>) => {
    const updateNodeData = vi.fn();
    const builder: BuilderContext = {
        lists: [{ id: 1, name: 'Newsletter' }],
        tags: [],
        sequences: [],
        isEditable: true,
        nodeContactsUrl: null,
        updateNodeData,
        confirmRemoveNode: vi.fn(),
        openAddStepModal: vi.fn(),
    };

    const wrapper = mount(TriggerNode, {
        // The node reads only id and data. Vue Flow passes the other NodeProps.
        props: { id: 'trigger-1', data } as never,
        global: { provide: { [builderKey as symbol]: builder } },
    });

    return { wrapper, updateNodeData };
};

describe('TriggerNode link clicked trigger', () => {
    it('offers the link clicked trigger type', () => {
        const { wrapper } = mountNode({
            trigger_type: 'contact_added_to_list',
            value: 1,
        });

        const labels = wrapper
            .get('select')
            .findAll('option')
            .map((option) => option.text());

        expect(labels).toContain('Link clicked');
    });

    it('clears the value and the link name when the type changes', async () => {
        const { wrapper, updateNodeData } = mountNode({
            trigger_type: 'contact_added_to_list',
            value: 1,
        });

        await wrapper.get('select').setValue('link_clicked');

        expect(updateNodeData).toHaveBeenCalledWith(
            'trigger-1',
            expect.objectContaining({
                trigger_type: 'link_clicked',
                value: null,
                link_name: null,
            }),
        );
    });

    it('shows a text input with suggestions and stores the name in link_name', async () => {
        const { wrapper, updateNodeData } = mountNode({
            trigger_type: 'link_clicked',
            link_name: 'black-friday',
        });

        const input = wrapper.get('input[type="text"]');
        expect((input.element as HTMLInputElement).value).toBe('black-friday');

        const suggestions = wrapper
            .findAll(`datalist#${input.attributes('list')} option`)
            .map((option) => option.attributes('value'));
        expect(suggestions).toEqual(['black-friday', 'hero-cta']);

        await input.setValue('Spring Sale');

        expect(updateNodeData).toHaveBeenLastCalledWith('trigger-1', {
            link_name: 'Spring Sale',
        });
    });

    it('shows the normalized name that the server matches', () => {
        const { wrapper } = mountNode({
            trigger_type: 'link_clicked',
            link_name: 'Spring Sale',
        });

        expect(wrapper.text()).toContain('Matches links named spring-sale');
    });

    it('asks for a link name while the trigger has none', () => {
        const { wrapper } = mountNode({ trigger_type: 'link_clicked' });

        expect(wrapper.text()).toContain('Enter a link name.');
    });
});

describe('link trigger rules', () => {
    it('needs a link name with a letter or a digit', () => {
        expect(linkTriggerErrors({ trigger_type: 'link_clicked' })).toEqual({
            link_name: LINK_NAME_MESSAGE,
        });
        expect(
            linkTriggerErrors({
                trigger_type: 'link_clicked',
                link_name: '!!',
            }),
        ).toEqual({ link_name: LINK_NAME_MESSAGE });
        expect(
            linkTriggerErrors({
                trigger_type: 'link_clicked',
                link_name: 'a'.repeat(101),
            }),
        ).toEqual({ link_name: LINK_NAME_MESSAGE });
        expect(
            linkTriggerErrors({
                trigger_type: 'link_clicked',
                link_name: 'Black Friday',
            }),
        ).toEqual({});
        expect(linkTriggerErrors({ trigger_type: 'tag_added' })).toEqual({});
    });

    it('puts the error on the link name of the trigger in the browser check', () => {
        const errors = clientWorkflowErrors({
            nodes: [
                {
                    id: 'trigger-1',
                    type: 'trigger',
                    position: { x: 0, y: 0 },
                    data: { trigger_type: 'link_clicked' },
                },
            ],
            edges: [],
        });

        expect(errors['workflow.nodes.0.data.link_name']).toBe(
            LINK_NAME_MESSAGE,
        );
    });
});
