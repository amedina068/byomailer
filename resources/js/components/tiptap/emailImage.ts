import Image from '@tiptap/extension-image';

/**
 * Email clients ignore classes because a sent email has no stylesheet.
 * The style is inline so that a wide image fits a phone screen.
 */
export const EMAIL_IMAGE_STYLE =
    'max-width: 100%; height: auto; border-radius: 8px';

export const EmailImage = Image.configure({
    HTMLAttributes: {
        style: EMAIL_IMAGE_STYLE,
    },
});
