import { describe, expect, it } from 'vitest';

import { normalizeFilters } from '../newsletterFilters';

describe('normalizeFilters', () => {
    it('returns no filters for an empty or missing list', () => {
        expect(normalizeFilters(null)).toEqual([]);
        expect(normalizeFilters([])).toEqual([]);
    });

    it('gives a legacy attribute rule the operator "equals"', () => {
        expect(
            normalizeFilters([{ category: 'attributes', values: ['plan', 7] }]),
        ).toEqual([
            {
                connector: 'and',
                category: 'attributes',
                mode: 'all',
                values: [
                    { key: 'plan', operator: 'equals', value: '' },
                    { key: '7', operator: 'equals', value: '' },
                ],
            },
        ]);
    });

    it('keeps a filter of another category as it is', () => {
        const filter = {
            connector: 'or' as const,
            category: 'tags' as const,
            mode: 'any' as const,
            values: [1],
        };

        expect(normalizeFilters([filter])).toEqual([filter]);
    });
});
