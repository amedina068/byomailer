import type { FlashProps } from '@/types';

/** The fields of a finished Inertia visit that decide if its flash is fresh. */
export interface FinishedVisit {
    cancelled: boolean;
    interrupted: boolean;
    only: string[];
    except: string[];
    method: string;
    url: URL;
}

export interface FlashToast {
    variant: 'success' | 'error';
    message: string;
    /** In milliseconds. Without it, the toast keeps its default duration. */
    duration?: number;
}

/**
 * The test-send success text can be about 25 words, and it is the only
 * proof of what the send did. It stays longer than other toasts.
 */
const TEST_SEND_DURATION = 8000;

/** Is this visit a test send of a newsletter or a sequence step? */
function isTestSend(visit: FinishedVisit): boolean {
    return visit.method === 'post' && visit.url.pathname.endsWith('/test-mail');
}

/**
 * Did the server send a new `flash` prop for this visit? A cancelled or
 * interrupted visit and a partial reload without `flash` keep the old value,
 * and a toast from that old value repeats a message the user already saw.
 */
export function visitRefreshedFlash(visit: FinishedVisit): boolean {
    if (visit.cancelled || visit.interrupted) {
        return false;
    }

    if (visit.only.length > 0 && !visit.only.includes('flash')) {
        return false;
    }

    return !visit.except.includes('flash');
}

/** The toasts to show for the shared `flash` prop after a visit. */
export function flashToasts(
    visit: FinishedVisit,
    flash: Partial<FlashProps> | null | undefined,
): FlashToast[] {
    if (!flash || !visitRefreshedFlash(visit)) {
        return [];
    }

    const toasts: FlashToast[] = [];

    if (flash.success) {
        const success: FlashToast = {
            variant: 'success',
            message: flash.success,
        };

        if (isTestSend(visit)) {
            success.duration = TEST_SEND_DURATION;
        }

        toasts.push(success);
    }

    if (flash.error) {
        toasts.push({ variant: 'error', message: flash.error });
    }

    return toasts;
}
