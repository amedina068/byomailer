import {
    isMissing,
    type ConditionCategory,
    type ConditionFilter,
    type ConditionOptions,
    type StoredCondition,
} from '@/lib/conditionFilters';
import { VALUELESS_ATTRIBUTE_OPERATORS } from '@/types/newsletters';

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
                    (pair.value ?? '') !== ''),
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

        return segment ? segment.archived : !options.truncated.segments;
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
