import { buildDefaultFilter } from '@/components/newsletters/filters/filterDefaults';
import { filterClause } from '@/lib/filterSentence';
import {
    VALUELESS_ATTRIBUTE_OPERATORS,
    type AttributeFilter,
    type FilterConnector,
    type ListFilter,
    type TagFilter,
    type TopicFilter,
} from '@/types/newsletters';

/** The JSON of `GET condition-options`: the client's picker choices. */
export interface ConditionOptions {
    tags: { name: string }[];
    lists: { id: number; name: string }[];
    topics: { id: number; name: string; list_name: string | null }[];
    attribute_keys: string[];
    segments: { id: number; name: string; archived: boolean }[];
}

export type ConditionFilter =
    AttributeFilter | TagFilter | ListFilter | TopicFilter;
export type ConditionCategory = ConditionFilter['category'];

/** The value of `data-bm-condition`: a filter list or one segment. */
export type ConditionValue = ConditionFilter[] | { segment_id: number };

/** A stored value that is not valid stays as its raw string. */
export type StoredCondition = ConditionValue | string;

const CATEGORIES: ConditionCategory[] = [
    'attributes',
    'tags',
    'lists',
    'topics',
];

const isRecord = (value: unknown): value is Record<string, unknown> =>
    typeof value === 'object' && value !== null;

const isFilter = (value: unknown): value is ConditionFilter =>
    isRecord(value) &&
    CATEGORIES.includes(value.category as ConditionCategory) &&
    Array.isArray(value.values);

const isConditionValue = (value: unknown): value is ConditionValue =>
    Array.isArray(value)
        ? value.every(isFilter)
        : isRecord(value) && Number.isInteger(value.segment_id);

export const parseCondition = (raw: string): StoredCondition => {
    try {
        const value: unknown = JSON.parse(raw);

        return isConditionValue(value) ? value : raw;
    } catch {
        return raw;
    }
};

export const serializeCondition = (value: StoredCondition): string =>
    typeof value === 'string' ? value : JSON.stringify(value);

export const defaultConditionFilter = (
    category: ConditionCategory,
    connector: FilterConnector = 'and',
): ConditionFilter =>
    buildDefaultFilter(category, connector) as ConditionFilter;

const MISSING_VALUE_REASONS: Record<ConditionCategory, string> = {
    attributes: 'Pick an attribute and enter a value.',
    tags: 'Pick at least one tag.',
    lists: 'Pick at least one list.',
    topics: 'Pick at least one topic.',
};

const filterHasValues = (filter: ConditionFilter): boolean => {
    if (filter.values.length === 0) {
        return false;
    }

    if (filter.category === 'attributes') {
        return filter.values.every(
            (pair) =>
                pair.key !== '' &&
                (VALUELESS_ATTRIBUTE_OPERATORS.includes(pair.operator) ||
                    pair.value !== ''),
        );
    }

    if (filter.category === 'tags') {
        return filter.values.every((name) => name.trim() !== '');
    }

    return filter.values.every((id) => id > 0);
};

export const isConditionComplete = (
    value: StoredCondition,
): { complete: boolean; reason: string | null } => {
    const incomplete = (reason: string) => ({ complete: false, reason });

    if (typeof value === 'string') {
        return incomplete('This condition is not valid. Set it again.');
    }

    if (!Array.isArray(value)) {
        return value.segment_id > 0
            ? { complete: true, reason: null }
            : incomplete('Pick a segment.');
    }

    if (value.length === 0) {
        return incomplete('Add at least one filter.');
    }

    const open = value.find((filter) => !filterHasValues(filter));

    return open
        ? incomplete(MISSING_VALUE_REASONS[open.category])
        : { complete: true, reason: null };
};

type ReferenceFilter = TagFilter | ListFilter | TopicFilter;

const isMissing = (
    filter: ReferenceFilter,
    value: string | number,
    options: ConditionOptions,
): boolean => {
    if (filter.category === 'tags') {
        return !options.tags.some((tag) => tag.name === value);
    }

    return !options[filter.category].some((item) => item.id === value);
};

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

const filterMatchesNobody = (
    filter: ConditionFilter,
    options: ConditionOptions,
): boolean => {
    if (filter.category === 'attributes') {
        return false;
    }

    const missing = (filter.values as (string | number)[]).map((value) =>
        isMissing(filter, value, options),
    );

    // "any" ignores a missing value. "all" and "none" with one match nobody.
    return filter.mode === 'any'
        ? missing.every(Boolean)
        : missing.some(Boolean);
};

/**
 * True when a deleted reference or an archived segment means that no contact
 * can see the section. "and" binds tighter than "or", as in the audience query.
 */
export const conditionMatchesNobody = (
    value: StoredCondition,
    options: ConditionOptions,
): boolean => {
    if (typeof value === 'string') {
        return false;
    }

    if (!Array.isArray(value)) {
        const segment = options.segments.find((s) => s.id === value.segment_id);

        return !segment || segment.archived;
    }

    let everyGroupMatchesNobody = true;
    let groupMatchesNobody = false;

    value.forEach((filter, index) => {
        if (index > 0 && filter.connector === 'or') {
            everyGroupMatchesNobody &&= groupMatchesNobody;
            groupMatchesNobody = false;
        }

        groupMatchesNobody ||= filterMatchesNobody(filter, options);
    });

    return value.length > 0 && everyGroupMatchesNobody && groupMatchesNobody;
};
