import { buildDefaultFilter } from '@/components/newsletters/filters/filterDefaults';
import {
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
    /** True when the server sent only the first rows of that list. */
    truncated: Record<
        'tags' | 'lists' | 'topics' | 'attribute_keys' | 'segments',
        boolean
    >;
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

const isOptionalString = (value: unknown): boolean =>
    value === undefined || typeof value === 'string';

/** The element type of `values` for each category, as the server reads it. */
const IS_FILTER_VALUE: Record<ConditionCategory, (value: unknown) => boolean> =
    {
        attributes: (pair) =>
            isRecord(pair) &&
            typeof pair.key === 'string' &&
            isOptionalString(pair.operator) &&
            isOptionalString(pair.value),
        tags: (name) => typeof name === 'string',
        lists: (id) => Number.isInteger(id) && (id as number) > 0,
        topics: (id) => Number.isInteger(id) && (id as number) > 0,
    };

const isFilter = (value: unknown): value is ConditionFilter =>
    isRecord(value) &&
    CATEGORIES.includes(value.category as ConditionCategory) &&
    Array.isArray(value.values) &&
    value.values.every(IS_FILTER_VALUE[value.category as ConditionCategory]);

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

export type ReferenceFilter = TagFilter | ListFilter | TopicFilter;

/**
 * True when the tag, list or topic is not in the options of the client.
 * A value that is not in a truncated list is unknown, not missing.
 */
export const isMissing = (
    filter: ReferenceFilter,
    value: string | number,
    options: ConditionOptions,
): boolean => {
    if (options.truncated[filter.category]) {
        return false;
    }

    // MySQL compares tag names without case, so a case change is not a delete.
    if (filter.category === 'tags') {
        const name = String(value).toLowerCase();

        return !options.tags.some((tag) => tag.name.toLowerCase() === name);
    }

    return !options[filter.category].some((item) => item.id === value);
};
