import { onScopeDispose, toValue, watch, type MaybeRefOrGetter } from 'vue';

/** The key in `history.state` that marks the entry of an open dialog. */
const MARKER = 'bmCloseOnBack';

interface DialogEntry {
    id: string;
    url: string;
    close: () => void;
}

/** Returns true when it handled the event. Then Inertia does not see it. */
export type BackHandler = (event: PopStateEvent) => boolean;

/** The dialogs that have a history entry, the top dialog last. */
const entries: DialogEntry[] = [];
/** The entries that Back closed. Forward can go to them again. */
const closedByBack = new Set<string>();
/** The page handlers, for example the leave guard. They run after the dialogs. */
const pageHandlers: BackHandler[] = [];
/** The number of `history.back()` calls of this module that did not arrive. */
let quietPops = 0;
let installed = false;
let lastId = 0;

const handleDialogs: BackHandler = (event) => {
    // This module went back to remove the entry of a closed dialog.
    if (quietPops > 0) {
        quietPops--;

        return true;
    }

    const top = entries.at(-1);

    if (top) {
        // A change of the hash only does not leave the entry of the dialog.
        if (event.state === null) {
            return false;
        }

        entries.pop();
        closedByBack.add(top.id);
        top.close();

        // Back went to the page entry under the dialog. Inertia must not
        // swap the page, and the leave guard must not ask.
        return window.location.href === top.url;
    }

    // Forward went to the entry of a dialog that Back closed. The dialog
    // stays closed, so go back to the page entry.
    const id: unknown = event.state?.[MARKER];

    if (typeof id === 'string' && closedByBack.has(id)) {
        quietPops++;
        window.history.back();

        return true;
    }

    return false;
};

const onPopstate = (event: PopStateEvent): void => {
    const handled =
        handleDialogs(event) ||
        [...pageHandlers].some((handler) => handler(event));

    if (handled) {
        event.stopImmediatePropagation();
    }
};

/**
 * Adds the one `popstate` listener for Back and Forward. Call it before
 * Inertia starts: Chromium runs the `window` listeners in the order that
 * they were added, also with `capture`, and Inertia swaps the page in its
 * own listener. The call is safe to repeat.
 */
export function listenForBack(): void {
    if (installed || typeof window === 'undefined') {
        return;
    }

    installed = true;
    window.addEventListener('popstate', onPopstate, { capture: true });
}

/**
 * Runs `handler` on Back and Forward, after the dialogs and before Inertia.
 * Returns the function that removes the handler.
 */
export function onPageBack(handler: BackHandler): () => void {
    listenForBack();
    pageHandlers.push(handler);

    return () => {
        const index = pageHandlers.indexOf(handler);

        if (index !== -1) {
            pageHandlers.splice(index, 1);
        }
    };
}

/**
 * Makes the browser Back button close a dialog, and keeps the user on the page.
 *
 * When the dialog opens, it adds a history entry with the same URL. Back
 * removes that entry and closes the dialog. When the dialog closes in a
 * different way (Escape, Cancel, Apply), the composable removes the entry
 * with `history.back()`, and Inertia and the leave guard do not see it.
 *
 * Do not use it for a dialog that starts a visit to a different page when
 * it closes. That visit and the `history.back()` can arrive in the wrong order.
 */
export function useCloseOnBack(
    isOpen: MaybeRefOrGetter<boolean>,
    close: () => void,
): void {
    listenForBack();

    let entry: DialogEntry | null = null;

    const push = (): void => {
        if (entry) {
            return;
        }

        const own: DialogEntry = {
            id: `${Date.now()}-${++lastId}`,
            url: window.location.href,
            close: () => {
                entry = null;
                close();
            },
        };

        // Keep the Inertia page in the state. If Inertia reads this entry
        // later, it shows the same page.
        window.history.pushState(
            { ...window.history.state, [MARKER]: own.id },
            '',
            own.url,
        );
        entries.push(own);
        entry = own;
    };

    /** Forgets the entry. With `goBack`, it also removes the entry from history. */
    const release = (goBack: boolean): void => {
        if (!entry) {
            return;
        }

        const own = entry;
        const isTop = entries.at(-1) === own;
        entry = null;
        entries.splice(entries.indexOf(own), 1);

        if (goBack && isTop && window.location.href === own.url) {
            quietPops++;
            window.history.back();
        }
    };

    watch(
        () => toValue(isOpen),
        (open) => (open ? push() : release(true)),
        { immediate: true },
    );

    // The dialog can unmount while it is open, for example when Inertia
    // shows a different page. A `history.back()` then can undo that visit,
    // so the entry stays in history.
    onScopeDispose(() => release(false));
}
