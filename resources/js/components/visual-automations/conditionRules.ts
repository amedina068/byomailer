/**
 * The fields of the engagement, attribute, segment and random split
 * conditions. The rules copy `App\Support\VisualAutomationConditionRules`
 * and `App\Support\ContactAttributeCondition`, so the browser finds the
 * same errors as the server.
 */
import type { ConditionBranchType } from './types';

export const MAX_ENGAGEMENT_DAYS = 365;
export const DEFAULT_ENGAGEMENT_DAYS = 30;
export const MIN_PERCENT = 1;
export const MAX_PERCENT = 99;
export const DEFAULT_PERCENT = 50;

export type AttributeOperator =
    | 'equals'
    | 'not_equals'
    | 'contains'
    | 'is_set'
    | 'is_not_set'
    | 'greater_than'
    | 'less_than';

export const ATTRIBUTE_OPERATOR_LABELS: Record<AttributeOperator, string> = {
    equals: 'Is',
    not_equals: 'Is not',
    contains: 'Contains',
    is_set: 'Has any value',
    is_not_set: 'Has no value',
    greater_than: 'Is greater than',
    less_than: 'Is less than',
};

const VALUELESS_OPERATORS: string[] = ['is_set', 'is_not_set'];
const NUMERIC_OPERATORS: string[] = ['greater_than', 'less_than'];

/** The same characters as the attribute names of the audience filters. */
const ATTRIBUTE_KEY_PATTERN = /^[\p{L}\p{N} ._-]+$/u;

const ENGAGEMENT_TYPES: string[] = ['opened_email', 'clicked_email'];

/** The condition types that need no target, or whose target is optional. */
const OPTIONAL_VALUE_TYPES: string[] = [
    ...ENGAGEMENT_TYPES,
    'attribute',
    'random_split',
];

export const isEngagement = (type: string | undefined): boolean =>
    ENGAGEMENT_TYPES.includes(type ?? '');

export const conditionValueIsOptional = (type: unknown): boolean =>
    typeof type === 'string' && OPTIONAL_VALUE_TYPES.includes(type);

export const operatorNeedsValue = (operator: unknown): boolean =>
    !VALUELESS_OPERATORS.includes(String(operator ?? ''));

export const operatorNeedsNumber = (operator: unknown): boolean =>
    NUMERIC_OPERATORS.includes(String(operator ?? ''));

/** Makes a whole number from min to max. A value that is not a number gives min. */
export function clampWhole(value: number, min: number, max: number): number {
    if (!Number.isFinite(value)) {
        return min;
    }

    return Math.min(max, Math.max(min, Math.round(value)));
}

const FIELD_KEYS = [
    'days',
    'percent',
    'attribute_key',
    'operator',
    'attribute_value',
] as const;

/**
 * The data fields of a new condition type. The fields of the old type are
 * set to undefined, so the saved node keeps only the fields of its type.
 */
export function conditionFieldDefaults(
    type: ConditionBranchType,
): Record<string, unknown> {
    const cleared: Record<string, unknown> = Object.fromEntries(
        FIELD_KEYS.map((key) => [key, undefined]),
    );

    if (isEngagement(type)) {
        return { ...cleared, days: DEFAULT_ENGAGEMENT_DAYS };
    }

    if (type === 'random_split') {
        return { ...cleared, percent: DEFAULT_PERCENT };
    }

    if (type === 'attribute') {
        return {
            ...cleared,
            attribute_key: '',
            operator: 'equals',
            attribute_value: '',
        };
    }

    return cleared;
}

const isWholeNumberIn = (value: unknown, min: number, max: number): boolean => {
    const number = typeof value === 'string' ? Number(value) : value;

    return (
        typeof number === 'number' &&
        Number.isInteger(number) &&
        number >= min &&
        number <= max
    );
};

const isNumeric = (value: string): boolean =>
    value !== '' && Number.isFinite(Number(value));

function attributeErrors(
    data: Record<string, unknown>,
): Record<string, string> {
    const errors: Record<string, string> = {};
    const key =
        typeof data.attribute_key === 'string' ? data.attribute_key : '';
    const value =
        data.attribute_value == null ? '' : String(data.attribute_value).trim();

    if (key.trim() === '') {
        errors.attribute_key = 'Enter the name of the attribute.';
    } else if (!ATTRIBUTE_KEY_PATTERN.test(key)) {
        errors.attribute_key =
            'An attribute name can have only letters, numbers, spaces, dots, dashes and underscores.';
    }

    if (!(String(data.operator ?? '') in ATTRIBUTE_OPERATOR_LABELS)) {
        errors.operator = 'Select how to compare the attribute.';

        return errors;
    }

    if (!operatorNeedsValue(data.operator)) {
        return errors;
    }

    if (value === '') {
        errors.attribute_value = 'Enter a value to compare with.';
    } else if (operatorNeedsNumber(data.operator) && !isNumeric(value)) {
        errors.attribute_value = 'Enter a number to compare with.';
    }

    return errors;
}

/** The field errors of one condition, by data field. */
export function conditionFieldErrors(
    data: Record<string, unknown>,
): Record<string, string> {
    const type = data.condition_type as string | undefined;

    if (
        isEngagement(type) &&
        !isWholeNumberIn(data.days, 1, MAX_ENGAGEMENT_DAYS)
    ) {
        return {
            days: `Enter a whole number of days from 1 to ${MAX_ENGAGEMENT_DAYS}.`,
        };
    }

    if (
        type === 'random_split' &&
        !isWholeNumberIn(data.percent, MIN_PERCENT, MAX_PERCENT)
    ) {
        return {
            percent: `Enter a whole percent from ${MIN_PERCENT} to ${MAX_PERCENT}.`,
        };
    }

    return type === 'attribute' ? attributeErrors(data) : {};
}

/**
 * The label of a branch. A random split shows the share of each branch,
 * for example "Yes (30%)" and "No (70%)".
 */
export function branchLabel(
    data: Record<string, unknown> | undefined,
    handle: string | null,
): string {
    const label = handle === 'yes' ? 'Yes' : 'No';
    const percent = Number(data?.percent);

    if (
        data?.condition_type !== 'random_split' ||
        !isWholeNumberIn(percent, MIN_PERCENT, MAX_PERCENT)
    ) {
        return label;
    }

    return `${label} (${handle === 'yes' ? percent : 100 - percent}%)`;
}
