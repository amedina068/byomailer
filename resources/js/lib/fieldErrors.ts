/** The id of the InputError message that belongs to a field. */
export function fieldErrorId(fieldId: string): string {
    return `${fieldId}-error`;
}

/**
 * The ARIA attributes that link a field to its InputError message. A field
 * with no error gets no attributes.
 */
export function fieldErrorAttrs(
    fieldId: string,
    message?: string | null,
): Record<string, string> {
    if (!message) {
        return {};
    }

    return {
        'aria-invalid': 'true',
        'aria-describedby': fieldErrorId(fieldId),
    };
}
