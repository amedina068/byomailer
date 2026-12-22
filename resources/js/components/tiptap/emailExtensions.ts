import Image from '@tiptap/extension-image';
import TextAlign from '@tiptap/extension-text-align';
import Underline from '@tiptap/extension-underline';
import StarterKit from '@tiptap/starter-kit';

import { TrackedLink } from '@/components/tiptap/TrackedLink';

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

/** The extensions that define the HTML that the editor saves for an email. */
export const EMAIL_CONTENT_EXTENSIONS = [
    StarterKit.configure({
        heading: {
            levels: [1, 2, 3],
        },
        link: false,
    }),
    Underline,
    EmailImage,
    TrackedLink.configure({
        openOnClick: false,
        HTMLAttributes: {
            style: 'color: #2563eb; text-decoration: underline',
        },
    }),
    TextAlign.configure({
        types: ['heading', 'paragraph'],
    }),
];
