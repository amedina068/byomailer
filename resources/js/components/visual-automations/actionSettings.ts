/**
 * The browser copy of the server rules for the action settings that are
 * not a record: the webhook address and the attribute of a set_attribute
 * action. The server (`VisualAutomationWorkflowValidator`) also checks
 * that the address resolves to a public IP. The browser cannot check DNS.
 */

/**
 * The actions that a save accepts with no value. Most of them point to no
 * tag, list, sequence or automation. A send_email action points to its
 * email, but a draft can have no email yet. The activation needs it.
 */
export const ACTIONS_WITHOUT_VALUE = [
    'unsubscribe_contact',
    'webhook',
    'set_attribute',
    'exit_automation',
    'send_email',
];

/** These names are columns of the contact, not custom attributes. */
export const RESERVED_ATTRIBUTE_KEYS = ['name', 'email'];

export const MAX_URL_LENGTH = 2048;

export const MAX_ATTRIBUTE_LENGTH = 255;

export const actionNeedsValue = (actionType: unknown): boolean =>
    !ACTIONS_WITHOUT_VALUE.includes(String(actionType));

/** The settings that a change of the action type must clear. */
export const CLEARED_SETTINGS = {
    url: undefined,
    attribute_key: undefined,
    attribute_value: undefined,
};

const text = (value: unknown): string =>
    typeof value === 'string' ? value.trim() : '';

function webhookErrors(url: string): Record<string, string> {
    if (url === '') {
        return { url: 'Enter the https address of the webhook.' };
    }

    if (url.length > MAX_URL_LENGTH) {
        return { url: `Enter at most ${MAX_URL_LENGTH} characters.` };
    }

    try {
        if (new URL(url).protocol === 'https:') {
            return {};
        }
    } catch {
        // An invalid address gets the same message as an http address.
    }

    return { url: 'Enter an address that starts with https://.' };
}

function attributeErrors(key: string, value: string): Record<string, string> {
    const errors: Record<string, string> = {};

    if (key === '') {
        errors.attribute_key = 'Enter the name of the attribute.';
    } else if (RESERVED_ATTRIBUTE_KEYS.includes(key.toLowerCase())) {
        errors.attribute_key = `The attribute name "${key}" is reserved. Use another name.`;
    } else if (key.length > MAX_ATTRIBUTE_LENGTH) {
        errors.attribute_key = `Enter at most ${MAX_ATTRIBUTE_LENGTH} characters.`;
    }

    if (value === '') {
        errors.attribute_value = 'Enter the value of the attribute.';
    } else if (value.length > MAX_ATTRIBUTE_LENGTH) {
        errors.attribute_value = `Enter at most ${MAX_ATTRIBUTE_LENGTH} characters.`;
    }

    return errors;
}

/** The errors of the settings of one action, by data field. */
export function actionSettingErrors(
    data: Record<string, unknown>,
): Record<string, string> {
    switch (data.action_type) {
        case 'webhook':
            return webhookErrors(text(data.url));
        case 'set_attribute':
            return attributeErrors(
                text(data.attribute_key),
                text(data.attribute_value),
            );
        default:
            return {};
    }
}
