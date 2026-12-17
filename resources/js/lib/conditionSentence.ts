import {
    isMissing,
    type ConditionFilter,
    type ConditionOptions,
    type ReferenceFilter,
    type StoredCondition,
} from '@/lib/conditionFilters';
import { filterClause } from '@/lib/filterSentence';

const referenceName = (
    filter: ReferenceFilter,
    value: string | number,
    options: ConditionOptions,
): string => {
    if (isMissing(filter, value, options)) {
        return filter.category === 'tags'
            ? `${value} (deleted)`
            : `#${value} (deleted)`;
    }

    if (filter.category === 'topics') {
        const topic = options.topics.find((item) => item.id === value)!;

        return topic.list_name
            ? `${topic.name} (${topic.list_name})`
            : topic.name;
    }

    return filter.category === 'lists'
        ? options.lists.find((item) => item.id === value)!.name
        : String(value);
};

const PHRASES: Record<
    ReferenceFilter['category'],
    { has: string; hasNot: string; one: string; many: string }
> = {
    tags: { has: 'has', hasNot: 'does not have', one: 'tag', many: 'tags' },
    lists: { has: 'is on', hasNot: 'is not on', one: 'list', many: 'lists' },
    topics: {
        has: 'is subscribed to',
        hasNot: 'is not subscribed to',
        one: 'topic',
        many: 'topics',
    },
};

const referenceClause = (
    filter: ReferenceFilter,
    options: ConditionOptions,
): string => {
    const phrase = PHRASES[filter.category];
    const verb = filter.mode === 'none' ? phrase.hasNot : phrase.has;
    const names = (filter.values as (string | number)[]).map((value) =>
        referenceName(filter, value, options),
    );

    if (names.length === 1) {
        return `${verb} ${phrase.one} ${names[0]}`;
    }

    const quantity = filter.mode === 'all' ? 'all' : 'any';

    return `${verb} ${quantity} of the ${phrase.many} ${names.join(', ')}`;
};

const clause = (filter: ConditionFilter, options: ConditionOptions): string => {
    if (filter.category !== 'attributes') {
        return referenceClause(filter, options);
    }

    const text = filterClause(filter, {
        lists: [],
        topics: [],
        newsletters: [],
    });

    return text.charAt(0).toLowerCase() + text.slice(1);
};

/** The text after "Shown only if:", for example "has tag vip". */
export const conditionSentence = (
    value: StoredCondition,
    options: ConditionOptions,
): string => {
    if (typeof value === 'string') {
        return 'Invalid condition';
    }

    if (!Array.isArray(value)) {
        const segment = options.segments.find((s) => s.id === value.segment_id);

        if (!segment) {
            return `is in segment #${value.segment_id} (deleted)`;
        }

        return `is in segment ${segment.name}${segment.archived ? ' (archived)' : ''}`;
    }

    return value
        .map((filter, index) => {
            const prefix = index === 0 ? '' : `${filter.connector} `;

            return prefix + clause(filter, options);
        })
        .join(' ');
};
