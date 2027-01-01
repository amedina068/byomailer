/** Says when a sequence step sends, from its delay and its position. */
export function describeStepDelay(
    delay: number,
    type: 'days' | 'hours' | null | undefined,
    stepIndex: number,
): string {
    const unit = (type ?? 'days') === 'hours' ? 'hour' : 'day';
    const after =
        stepIndex <= 0
            ? 'after a contact is added to the sequence.'
            : 'after the previous email.';

    if (delay === 0) {
        return `Sends immediately ${after}`;
    }

    return `Sends ${delay} ${unit}${delay === 1 ? '' : 's'} ${after}`;
}
