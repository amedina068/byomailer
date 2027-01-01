import type {
    AttributeOperator,
    AttributeValue,
    FilterCategory,
    FilterConnector,
    FilterMode,
    NewsletterFilter,
} from '@/types/newsletters';
import { ATTRIBUTE_OPERATORS } from '@/types/newsletters';

type FilterForm = NewsletterFilter;

/**
 * Loosely-typed shape of a server-stored filter before normalization.
 * Covers all 7 filter categories; the backend FilterPreparationService
 * already cleans these, so most fields pass through unchanged.
 */
export type RawFilter = {
    connector?: FilterConnector;
    category?: FilterCategory;
    mode?: FilterMode;
    operator?: string;
    field?: string;
    values?: unknown;
};

/** Backfills missing `operator` on legacy attribute rules with `'equals'`. */
const normalizeAttributeValues = (raw: unknown): AttributeValue[] => {
    if (!Array.isArray(raw)) {
        return [];
    }

    return raw.map((value): AttributeValue => {
        if (typeof value === 'string') {
            return { key: value, operator: 'equals', value: '' };
        }

        if (typeof value === 'number') {
            return { key: String(value), operator: 'equals', value: '' };
        }

        const record = (value ?? {}) as Record<string, unknown>;
        const operator = record.operator as AttributeOperator | undefined;

        return {
            key: typeof record.key === 'string' ? record.key : '',
            operator:
                operator && ATTRIBUTE_OPERATORS.includes(operator)
                    ? operator
                    : 'equals',
            value: typeof record.value === 'string' ? record.value : '',
        };
    });
};

/**
 * Server-stored filters arrive already cleaned by the backend
 * FilterPreparationService. New-category filters (date / engagement /
 * location) pass straight through; only legacy attribute rules need
 * `operator` backfilled to `'equals'`.
 */
export const normalizeFilters = (
    rawFilters: RawFilter[] | null | undefined,
): FilterForm[] => {
    if (!rawFilters || rawFilters.length === 0) {
        return [];
    }

    return rawFilters.map((filter): FilterForm => {
        const connector: FilterConnector = filter.connector ?? 'and';
        const category: FilterCategory = filter.category ?? 'attributes';

        if (category === 'attributes') {
            return {
                connector,
                category: 'attributes',
                mode: (filter.mode ?? 'all') as FilterMode,
                values: normalizeAttributeValues(filter.values),
            };
        }

        return {
            ...(filter as unknown as FilterForm),
            connector,
        };
    });
};
