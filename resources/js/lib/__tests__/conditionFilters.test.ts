import { describe, expect, it } from 'vitest';

import {
    defaultConditionFilter,
    parseCondition,
    serializeCondition,
    type ConditionFilter,
    type ConditionOptions,
} from '@/lib/conditionFilters';
import { conditionSentence } from '@/lib/conditionSentence';
import {
    conditionMatchesNobody,
    isConditionComplete,
} from '@/lib/conditionState';

const OPTIONS: ConditionOptions = {
    tags: [{ name: 'vip' }, { name: 'gold' }, { name: 'ñandú' }],
    lists: [{ id: 1, name: 'Customers' }],
    topics: [{ id: 7, name: 'News', list_name: 'Customers' }],
    attribute_keys: ['plan'],
    segments: [
        { id: 3, name: 'Fans', archived: false },
        { id: 4, name: 'Old fans', archived: true },
    ],
    truncated: {
        tags: false,
        lists: false,
        topics: false,
        attribute_keys: false,
        segments: false,
    },
};

/** The server sent only the first rows of each list. */
const TRUNCATED: ConditionOptions = {
    ...OPTIONS,
    truncated: {
        tags: true,
        lists: true,
        topics: true,
        attribute_keys: true,
        segments: true,
    },
};

const tags = (
    mode: 'any' | 'all' | 'none',
    values: string[],
    connector: 'and' | 'or' = 'and',
): ConditionFilter => ({ connector, category: 'tags', mode, values });

const ids = (
    category: 'lists' | 'topics',
    mode: 'any' | 'all',
    values: number[],
    connector: 'and' | 'or' = 'and',
): ConditionFilter => ({ connector, category, mode, values });

describe('parseCondition and serializeCondition', () => {
    it('parses a filter list and writes the same JSON back', () => {
        const raw =
            '[{"connector":"and","category":"tags","mode":"any","values":["vip"]}]';

        expect(parseCondition(raw)).toEqual([tags('any', ['vip'])]);
        expect(serializeCondition(parseCondition(raw))).toBe(raw);
    });

    it('parses a segment condition', () => {
        expect(parseCondition('{"segment_id":3}')).toEqual({ segment_id: 3 });
    });

    it.each([
        '[{"category":',
        '42',
        '{"foo":1}',
        '[{"category":"date"}]',
        '[{"connector":"and","category":"attributes","mode":"all","values":[null]}]',
        '[{"connector":"and","category":"attributes","mode":"all","values":[{"operator":"is_set"}]}]',
        '[{"connector":"and","category":"tags","mode":"any","values":[1]}]',
        '[{"connector":"and","category":"lists","mode":"any","values":["x"]}]',
        '[{"connector":"and","category":"topics","mode":"any","values":[0]}]',
    ])('keeps the raw string of the invalid value %s', (raw) => {
        expect(parseCondition(raw)).toBe(raw);
        expect(serializeCondition(parseCondition(raw))).toBe(raw);
        expect(isConditionComplete(parseCondition(raw)).reason).toBe(
            'This condition is not valid. Set it again.',
        );
    });
});

describe('isConditionComplete', () => {
    it('accepts a filter list with values and a segment', () => {
        expect(isConditionComplete([tags('any', ['vip'])])).toEqual({
            complete: true,
            reason: null,
        });
        expect(isConditionComplete({ segment_id: 3 }).complete).toBe(true);
    });

    it.each([
        ['[{"broken', 'This condition is not valid. Set it again.'],
        [[], 'Add at least one filter.'],
        [[tags('any', [''])], 'Pick at least one tag.'],
        [[defaultConditionFilter('lists')], 'Pick at least one list.'],
        [[defaultConditionFilter('topics')], 'Pick at least one topic.'],
        [
            [defaultConditionFilter('attributes')],
            'Pick an attribute and enter a value.',
        ],
        [{ segment_id: 0 }, 'Pick a segment.'],
    ])('refuses %j with its reason', (value, reason) => {
        expect(isConditionComplete(value)).toEqual({ complete: false, reason });
    });

    it('reads a hand-written attribute pair with no value as incomplete', () => {
        const value = parseCondition(
            '[{"connector":"and","category":"attributes","mode":"all","values":[{"key":"plan","operator":"equals"}]}]',
        );

        expect(Array.isArray(value)).toBe(true);
        expect(isConditionComplete(value).reason).toBe(
            'Pick an attribute and enter a value.',
        );
    });

    it('accepts an attribute operator that needs no value', () => {
        const filter: ConditionFilter = {
            connector: 'or',
            category: 'attributes',
            mode: 'all',
            values: [{ key: 'plan', operator: 'is_set', value: '' }],
        };

        expect(defaultConditionFilter('attributes', 'or').connector).toBe('or');
        expect(isConditionComplete([filter]).complete).toBe(true);
    });
});

describe('conditionSentence', () => {
    it('describes each category with the names of the options', () => {
        const value: ConditionFilter[] = [
            tags('any', ['vip']),
            ids('lists', 'all', [1], 'or'),
            ids('topics', 'any', [7]),
            {
                connector: 'and',
                category: 'attributes',
                mode: 'all',
                values: [{ key: 'plan', operator: 'equals', value: 'pro' }],
            },
        ];

        expect(conditionSentence(value, OPTIONS)).toBe(
            'has tag vip or is on list Customers and is subscribed to topic News (Customers) and contact attribute plan is pro',
        );
    });

    it('reads mode none as "does not have" and joins many names', () => {
        expect(conditionSentence([tags('none', ['vip'])], OPTIONS)).toBe(
            'does not have tag vip',
        );
        expect(
            conditionSentence([tags('none', ['vip', 'gold'])], OPTIONS),
        ).toBe('does not have any of the tags vip, gold');
        expect(conditionSentence([tags('all', ['vip', 'gold'])], OPTIONS)).toBe(
            'has all of the tags vip, gold',
        );
    });

    it('marks a deleted tag, list, topic and segment', () => {
        const value = [
            tags('any', ['gone']),
            ids('lists', 'any', [9]),
            ids('topics', 'any', [8]),
        ];

        expect(conditionSentence(value, OPTIONS)).toBe(
            'has tag gone (deleted) and is on list #9 (deleted) and is subscribed to topic #8 (deleted)',
        );
        expect(conditionSentence({ segment_id: 5 }, OPTIONS)).toBe(
            'is in segment #5 (deleted)',
        );
    });

    it('does not call a reference deleted when its list is truncated', () => {
        const value = [
            tags('any', ['unknown']),
            ids('lists', 'any', [9]),
            ids('topics', 'any', [8]),
        ];

        expect(conditionSentence(value, TRUNCATED)).toBe(
            'has tag unknown and is on list #9 and is subscribed to topic #8',
        );
        expect(conditionSentence({ segment_id: 5 }, TRUNCATED)).toBe(
            'is in segment #5',
        );
    });

    it('finds a tag without case, as MySQL does', () => {
        const value = [tags('all', ['VIP', 'Ñandú'])];

        expect(conditionSentence(value, OPTIONS)).toBe(
            'has all of the tags VIP, Ñandú',
        );
        expect(conditionMatchesNobody(value, OPTIONS)).toBe(false);
    });

    it('marks an archived segment', () => {
        expect(conditionSentence({ segment_id: 4 }, OPTIONS)).toBe(
            'is in segment Old fans (archived)',
        );
        expect(conditionSentence({ segment_id: 3 }, OPTIONS)).toBe(
            'is in segment Fans',
        );
    });

    it('says that an invalid value is not valid', () => {
        expect(conditionSentence('[{"broken', OPTIONS)).toBe(
            'Invalid condition',
        );
    });

    it('never says "(not configured)" for a complete condition', () => {
        const complete: ConditionFilter[][] = [
            [tags('none', ['vip'])],
            [ids('lists', 'any', [1])],
            [ids('topics', 'any', [7])],
            [
                {
                    connector: 'and',
                    category: 'attributes',
                    mode: 'all',
                    values: [
                        { key: 'plan', operator: 'is_not_set', value: '' },
                    ],
                },
            ],
        ];

        for (const value of complete) {
            expect(isConditionComplete(value).complete).toBe(true);
            expect(conditionSentence(value, OPTIONS)).not.toContain(
                'not configured',
            );
        }
    });
});

describe('conditionMatchesNobody', () => {
    it.each([
        [[tags('any', ['vip', 'gone'])], false],
        [[tags('any', ['gone'])], true],
        [[tags('all', ['vip', 'gone'])], true],
        [[tags('none', ['gone'])], true],
        [[tags('any', ['gone']), tags('any', ['vip'], 'or')], false],
        [[tags('any', ['vip']), tags('any', ['gone'])], true],
        [{ segment_id: 3 }, false],
        [{ segment_id: 4 }, true],
        [{ segment_id: 5 }, true],
        ['[{"broken', false],
    ])('%j matches nobody: %s', (value, expected) => {
        expect(conditionMatchesNobody(value, OPTIONS)).toBe(expected);
    });

    it.each([
        [[tags('any', ['unknown'])]],
        [[tags('all', ['vip', 'unknown'])]],
        [[tags('none', ['unknown'])]],
        [[ids('lists', 'any', [9])]],
        [[ids('topics', 'all', [8])]],
        [{ segment_id: 5 }],
    ])('%j does not match nobody when its list is truncated', (value) => {
        expect(conditionMatchesNobody(value, TRUNCATED)).toBe(false);
    });
});
