import { afterEach, describe, expect, it, vi } from 'vitest';

const { toastError } = vi.hoisted(() => ({ toastError: vi.fn() }));

vi.mock('@/composables/useToast', () => ({ toast: { error: toastError } }));

import { scrollToFirstError, showSaveErrors } from '../saveErrors';

const error = (text: string): HTMLElement => {
    const element = document.createElement('div');
    element.setAttribute('data-input-error', '');
    element.textContent = text;
    element.scrollIntoView = vi.fn();
    document.body.appendChild(element);

    return element;
};

describe('saveErrors', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('scrolls the first field error with a message into view', async () => {
        const empty = error('');
        const first = error('The email content is not valid Liquid.');
        const second = error('The subject field is required.');

        await scrollToFirstError();

        expect(empty.scrollIntoView).not.toHaveBeenCalled();
        expect(first.scrollIntoView).toHaveBeenCalledWith(
            expect.objectContaining({ block: 'center' }),
        );
        expect(second.scrollIntoView).not.toHaveBeenCalled();
    });

    it('does nothing when no field has an error', async () => {
        const empty = error('');

        await scrollToFirstError();

        expect(empty.scrollIntoView).not.toHaveBeenCalled();
    });

    it('toasts a status error and scrolls to the first field error', async () => {
        toastError.mockReset();
        const first = error('The subject is not valid Liquid.');

        showSaveErrors({
            status: 'The newsletter started to send.',
            subject: 'The subject is not valid Liquid.',
        });
        await new Promise((resolve) => setTimeout(resolve));

        expect(toastError).toHaveBeenCalledWith(
            'The newsletter started to send.',
        );
        expect(first.scrollIntoView).toHaveBeenCalled();
    });

    it('does not toast field errors', () => {
        toastError.mockReset();

        showSaveErrors({ subject: 'The subject is not valid Liquid.' });

        expect(toastError).not.toHaveBeenCalled();
    });
});
