import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

import type { ListFilter, TagFilter, TopicFilter } from '@/types/newsletters';

import AttributeFilterEditor from '../AttributeFilterEditor.vue';
import LocationFilterEditor from '../LocationFilterEditor.vue';
import ValueListFilterEditor from '../ValueListFilterEditor.vue';

/** The accessible name of each "Remove" button, in DOM order. */
const removeNames = (wrapper: ReturnType<typeof mount>): string[] =>
    wrapper
        .findAll('button')
        .filter((button) => button.text() === 'Remove')
        .map((button) => button.attributes('aria-label') ?? '');

const LIST_PROPS = {
    index: 0,
    processing: false,
    tags: [{ id: 1, name: 'vip' }],
    lists: [{ id: 7, name: 'Customers' }],
    topics: [{ id: 9, name: 'Offers', list_id: 7, list_name: 'Customers' }],
};

describe('the Remove button of a filter value', () => {
    it.each<[string, TagFilter | ListFilter | TopicFilter, string[]]>([
        [
            'tags',
            {
                connector: 'and',
                category: 'tags',
                mode: 'any',
                values: ['vip', ''],
            },
            ['Remove tag vip', 'Remove tag 2'],
        ],
        [
            'lists',
            {
                connector: 'and',
                category: 'lists',
                mode: 'any',
                values: [7, 0],
            },
            ['Remove list Customers', 'Remove list 2'],
        ],
        [
            'topics',
            {
                connector: 'and',
                category: 'topics',
                mode: 'any',
                values: [9, 0],
            },
            ['Remove topic Offers', 'Remove topic 2'],
        ],
    ])('names the %s value that it removes', (_, filter, expected) => {
        const wrapper = mount(ValueListFilterEditor, {
            props: { ...LIST_PROPS, filter },
        });

        expect(removeNames(wrapper)).toEqual(expected);
    });

    it('names the attribute rule that it removes', () => {
        const wrapper = mount(AttributeFilterEditor, {
            props: {
                index: 0,
                processing: false,
                attributeKeys: ['plan'],
                filter: {
                    connector: 'and',
                    category: 'attributes',
                    mode: 'all',
                    values: [
                        { key: 'plan', operator: 'equals', value: 'pro' },
                        { key: '', operator: 'equals', value: '' },
                    ],
                },
            },
        });

        expect(removeNames(wrapper)).toEqual([
            'Remove attribute plan',
            'Remove attribute 2',
        ]);
    });

    it('names the country or timezone that it removes', () => {
        const wrapper = mount(LocationFilterEditor, {
            props: {
                index: 0,
                processing: false,
                countries: ['MX', 'US'],
                timezones: [],
                filter: {
                    connector: 'and',
                    category: 'location',
                    mode: 'any',
                    field: 'country',
                    values: ['MX', ''],
                },
            },
        });

        expect(removeNames(wrapper)).toEqual([
            'Remove country MX',
            'Remove country 2',
        ]);
    });
});
