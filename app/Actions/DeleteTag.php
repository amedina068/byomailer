<?php

namespace App\Actions;

use App\Models\Contact;
use App\Models\Tag;
use App\Support\AudienceUsage;
use App\Support\TagUsage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeleteTag
{
    /**
     * Delete the tag. A tag that a saved filter or an automation uses is
     * refused. An automation that keeps the id of a deleted tag fails on
     * each contact. Each contact loses the tag through syncTags(), so the
     * `removed_tag` automations and the sequence tag filters run.
     *
     * @throws ValidationException
     */
    public function handle(Tag $tag): void
    {
        if (($refusal = self::refusal($tag)) !== null) {
            throw ValidationException::withMessages(['tag' => $refusal]);
        }

        DB::transaction(function () use ($tag): void {
            $tag->contacts()->lazyById(200, 'contacts.id')->each(function (Contact $contact) use ($tag): void {
                $contact->syncTags($contact->tags()->whereKeyNot($tag->id)->pluck('tags.id')->all());
            });

            $tag->delete();
        });
    }

    /**
     * Why the tag cannot be deleted, or null when it can be deleted.
     */
    public static function refusal(Tag $tag): ?string
    {
        if (($uses = TagUsage::filtersOf($tag)) !== []) {
            return 'Saved filters use this tag: '.implode(', ', $uses).'. Remove the tag from these filters first.';
        }

        $usage = AudienceUsage::ofTag($tag);

        if (AudienceUsage::isInUse($usage)) {
            return 'These items use the tag: '.AudienceUsage::describe($usage).'. Remove the tag from them, then delete the tag.';
        }

        return null;
    }
}
