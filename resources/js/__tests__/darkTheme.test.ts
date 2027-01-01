/// <reference types="node" />
import { readFileSync } from 'node:fs';

import { describe, expect, it } from 'vitest';

// Vitest runs from the repository root.
const css = readFileSync('resources/css/app.css', 'utf8');

/**
 * The Dark appearance setting adds the `dark` class to <html>. Each color
 * token of the light theme must have a value in `.dark`, or a surface stays
 * light in the dark theme (QA S-13).
 */

type Tokens = Map<string, string>;

function tokensOf(selector: string): Tokens {
    const tokens: Tokens = new Map();
    const blocks = css.matchAll(/([^{}]+)\{([^{}]*)\}/g);

    for (const [, rawSelector, body] of blocks) {
        const normalized = rawSelector
            .replace(/\/\*[\s\S]*?\*\//g, '')
            .replace(/\s+/g, '');

        if (normalized !== selector) {
            continue;
        }

        for (const [, name, value] of body.matchAll(
            /--([a-z0-9-]+):\s*([^;]+);/g,
        )) {
            tokens.set(name, value.trim());
        }
    }

    return tokens;
}

const light = tokensOf(':root,.light');
const dark = tokensOf('.dark');

/** These tokens are the same in both themes. The sidebar is always dark. */
function isThemeInvariant(name: string): boolean {
    return /^(bm-radius|bm-font|bm-sidebar|sidebar|radius)/.test(name);
}

function hex(tokens: Tokens, name: string): string {
    const value = tokens.get(name);
    if (!value || !/^#[0-9A-Fa-f]{6}$/.test(value)) {
        throw new Error(`Token --${name} is not a 6-digit hex color`);
    }

    return value;
}

function luminance(color: string): number {
    const [r, g, b] = [1, 3, 5].map((start) => {
        const channel = parseInt(color.slice(start, start + 2), 16) / 255;

        return channel <= 0.03928
            ? channel / 12.92
            : ((channel + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrast(foreground: string, background: string): number {
    const [lighter, darker] = [
        luminance(foreground),
        luminance(background),
    ].sort((a, b) => b - a);

    return (lighter + 0.05) / (darker + 0.05);
}

describe('dark theme tokens', () => {
    it('finds the light and the dark token blocks', () => {
        expect(light.size).toBeGreaterThan(40);
        expect(dark.size).toBeGreaterThan(40);
    });

    it('makes the dark: variant follow the dark class, not the OS', () => {
        expect(css).toContain(
            '@custom-variant dark (&:where(.dark, .dark *));',
        );
    });

    const themed = [...light.keys()].filter((name) => !isThemeInvariant(name));

    for (const name of themed) {
        it(`--${name} has a dark value`, () => {
            expect(dark.has(name)).toBe(true);
        });
    }

    it('defines no dark token that the light theme does not have', () => {
        const extra = [...dark.keys()].filter((name) => !light.has(name));

        expect(extra).toEqual([]);
    });

    it('does not change the sidebar, the radius or the fonts', () => {
        const changed = [...dark.keys()].filter(isThemeInvariant);

        expect(changed).toEqual([]);
    });
});

describe('dark theme contrast', () => {
    const backgrounds = [
        'bm-base',
        'bm-surface',
        'bm-surface-2',
        'bm-elevated',
    ];

    for (const text of [
        'bm-text-1',
        'bm-text-2',
        'bm-text-3',
        'bm-text-4',
        'bm-accent',
        'bm-success',
        'bm-error',
        'bm-warning',
        'bm-info',
    ]) {
        for (const background of backgrounds) {
            it(`--${text} on --${background} reaches 4.5:1`, () => {
                expect(
                    contrast(hex(dark, text), hex(dark, background)),
                ).toBeGreaterThanOrEqual(4.5);
            });
        }
    }

    for (const status of ['success', 'error', 'warning', 'info']) {
        it(`the ${status} badge (--bm-${status} on --bm-${status}-light) reaches 4.5:1`, () => {
            expect(
                contrast(
                    hex(dark, `bm-${status}`),
                    hex(dark, `bm-${status}-light`),
                ),
            ).toBeGreaterThanOrEqual(4.5);
        });
    }

    const pairs: Array<[string, string]> = [
        ['bm-accent-text', 'bm-accent'],
        ['bm-accent-text', 'bm-accent-hover'],
        ['foreground', 'background'],
        ['card-foreground', 'card'],
        ['popover-foreground', 'popover'],
        ['primary-foreground', 'primary'],
        ['secondary-foreground', 'secondary'],
        ['muted-foreground', 'muted'],
        ['muted-foreground', 'background'],
        ['muted-foreground', 'card'],
        ['accent-foreground', 'accent'],
        ['destructive', 'background'],
        ['destructive', 'card'],
        ['destructive-foreground', 'destructive'],
    ];

    for (const [text, background] of pairs) {
        it(`--${text} on --${background} reaches 4.5:1`, () => {
            expect(
                contrast(hex(dark, text), hex(dark, background)),
            ).toBeGreaterThanOrEqual(4.5);
        });
    }
});
