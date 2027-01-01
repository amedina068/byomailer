import defaults from './elementDefaults.json';

export interface ElementDefault {
    fontFamily?: string;
    fontSize?: string;
    color?: string;
    fontWeight?: string;
    marginTop?: string;
    marginBottom?: string;
    textDecoration?: string;
}

/*
 * The values are in elementDefaults.json. The server reads the same file in
 * app/Support/EmailElementDefaults.php to style the HTML that it makes from
 * Markdown. If you change inlineElementDefaults(), make the same change in
 * that PHP class. Both sides run the cases in elementDefaultsParity.json.
 */
export const ELEMENT_DEFAULTS: Record<string, ElementDefault> =
    defaults.elements;

const DEFAULTABLE_PROPS = Object.entries(defaults.properties) as Array<
    [keyof ElementDefault, string]
>;

export const defaultsToCss = (selectorPrefix: string = ''): string => {
    const prefix = selectorPrefix ? `${selectorPrefix} ` : '';
    return Object.entries(ELEMENT_DEFAULTS)
        .map(([tag, def]) => {
            const lines = DEFAULTABLE_PROPS.map(([key, css]) => {
                const value = def[key];
                return value ? `  ${css}: ${value};` : null;
            })
                .filter((line): line is string => line !== null)
                .join('\n');
            return `${prefix}${tag} {\n${lines}\n}`;
        })
        .join('\n');
};

const hasStyleProperty = (style: string, property: string): boolean => {
    const pattern = new RegExp(`(?:^|;)\\s*${property}\\s*:`, 'i');
    return pattern.test(style);
};

const composeStyle = (
    existing: string,
    additions: Array<[string, string]>,
): string => {
    if (additions.length === 0) {
        return existing;
    }

    const additionStr = additions
        .map(([prop, val]) => `${prop}: ${val}`)
        .join('; ');
    const trimmed = existing.trim().replace(/;$/, '');

    if (!trimmed) {
        return additionStr;
    }

    return `${trimmed}; ${additionStr}`;
};

export const inlineElementDefaults = (html: string): string => {
    if (!html) {
        return html;
    }

    if (typeof DOMParser === 'undefined') {
        return html;
    }

    const doc = new DOMParser().parseFromString(
        `<root>${html}</root>`,
        'text/html',
    );
    const root = doc.querySelector('root');
    if (!root) {
        return html;
    }

    for (const tag of Object.keys(ELEMENT_DEFAULTS)) {
        const def = ELEMENT_DEFAULTS[tag];
        const elements = root.querySelectorAll(tag);
        for (const el of Array.from(elements)) {
            const existing = el.getAttribute('style') ?? '';
            const additions: Array<[string, string]> = [];

            for (const [key, css] of DEFAULTABLE_PROPS) {
                const value = def[key];
                if (!value) {
                    continue;
                }
                if (hasStyleProperty(existing, css)) {
                    continue;
                }
                additions.push([css, value]);
            }

            if (additions.length === 0) {
                continue;
            }

            el.setAttribute('style', composeStyle(existing, additions));
        }
    }

    return root.innerHTML;
};
