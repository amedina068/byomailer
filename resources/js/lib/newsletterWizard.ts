import newslettersRoutes, {
    create as newsletterCreate,
    index as newslettersIndex,
} from '@/routes/newsletters';
import type { BreadcrumbItem } from '@/types';

interface WizardDraft {
    id: number;
    subject?: string | null;
    html_content?: string | null;
}

/**
 * "Create newsletter" only for a new draft with no saved subject and no saved
 * content. Each other newsletter is an edit of a saved newsletter.
 */
export function newsletterWizardTitle(draft: WizardDraft | null): string {
    const isBlank = !draft?.subject?.trim() && !draft?.html_content?.trim();

    return isBlank ? 'Create newsletter' : 'Edit newsletter';
}

export function newsletterWizardBreadcrumbs(
    draft: WizardDraft | null,
): BreadcrumbItem[] {
    return [
        { title: 'Newsletters', href: newslettersIndex().url },
        {
            title: newsletterWizardTitle(draft),
            href: draft
                ? newslettersRoutes.content.show(draft.id).url
                : newsletterCreate().url,
        },
    ];
}
