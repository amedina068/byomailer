/**
 * One date format for the whole app. The month is a word ("Dec 17, 2026"),
 * so a reader cannot mix up the day and the month. Every function takes the
 * time zone of the account. When the zone is undefined, Intl uses the zone
 * of the browser.
 */
const LOCALE = 'en-US';

const DATE_OPTIONS: Intl.DateTimeFormatOptions = {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
};

const DATE_TIME_OPTIONS: Intl.DateTimeFormatOptions = {
    ...DATE_OPTIONS,
    hour: 'numeric',
    minute: '2-digit',
    timeZoneName: 'short',
};

type DateValue = string | null | undefined;

export interface RelativeTimeOptions {
    emptyLabel?: string;
    /** The current time in milliseconds. Tests set it. */
    now?: number;
}

/** Returns the zone when Intl knows it, otherwise undefined (the browser zone). */
export const resolveTimeZone = (
    timeZone?: string | null,
): string | undefined => {
    if (!timeZone) {
        return undefined;
    }

    try {
        new Intl.DateTimeFormat(LOCALE, { timeZone });

        return timeZone;
    } catch {
        return undefined;
    }
};

const parse = (value: DateValue): Date | null => {
    if (!value) {
        return null;
    }

    const date = new Date(value);

    return Number.isNaN(date.getTime()) ? null : date;
};

/** "Dec 17, 2026" */
export const formatDate = (
    value: DateValue,
    timeZone?: string,
    emptyLabel = '—',
): string => {
    const date = parse(value);

    return date
        ? date.toLocaleDateString(LOCALE, { ...DATE_OPTIONS, timeZone })
        : emptyLabel;
};

/** "Dec 17, 2026, 9:00 PM CST". With seconds: "Dec 17, 2026, 9:00:05 PM CST". */
export const formatDateTime = (
    value: DateValue,
    timeZone?: string,
    emptyLabel = '—',
    withSeconds = false,
): string => {
    const date = parse(value);

    return date
        ? date.toLocaleString(LOCALE, {
              ...DATE_TIME_OPTIONS,
              ...(withSeconds ? { second: '2-digit' } : {}),
              timeZone,
          })
        : emptyLabel;
};

/**
 * "just now", "19m ago", "3h ago", "4d ago" or "in 3h". After 30 days it
 * gives the full date. Show formatDateTime() in a title next to it.
 */
export const formatRelative = (
    value: DateValue,
    timeZone?: string,
    options: RelativeTimeOptions = {},
): string => {
    const { emptyLabel = 'never', now = Date.now() } = options;
    const date = parse(value);

    if (!date) {
        return emptyLabel;
    }

    const diffMinutes = Math.round((date.getTime() - now) / 60_000);
    const minutes = Math.abs(diffMinutes);
    const ago = (amount: string): string =>
        diffMinutes < 0 ? `${amount} ago` : `in ${amount}`;

    if (minutes < 1) {
        return 'just now';
    }

    if (minutes < 60) {
        return ago(`${minutes}m`);
    }

    const hours = Math.round(minutes / 60);

    if (hours < 24) {
        return ago(`${hours}h`);
    }

    const days = Math.round(hours / 24);

    if (days < 30) {
        return ago(`${days}d`);
    }

    return formatDate(value, timeZone);
};
