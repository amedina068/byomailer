<?php

namespace App\Http\Requests\Concerns;

use App\Enums\AbVariant;
use App\Models\Message;
use App\Models\Newsletter;

trait ReadsStoredNewsletterMessages
{
    /**
     * The stored messages of variant A and variant B of a newsletter of the
     * client. Variant A is the message that is not variant B: its variant is
     * null when the newsletter has no A/B test. The query reads the messages
     * only, because the controller reads the newsletter later and checks its
     * status. A new newsletter has no stored messages.
     *
     * @return array{?Message, ?Message}
     */
    protected function storedNewsletterMessages(mixed $newsletterId): array
    {
        if ($newsletterId === null) {
            return [null, null];
        }

        $messages = Message::query()->whereMorphedTo('messageable', Newsletter::class)->where('messageable_id', $newsletterId)->get();

        return [
            $messages->first(fn (Message $message): bool => $message->variant !== AbVariant::B),
            $messages->firstWhere('variant', AbVariant::B),
        ];
    }
}
