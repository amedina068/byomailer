<?php

namespace App\Services;

use App\Enums\NewsletterStatus;
use App\Http\Resources\NewsletterResource;
use App\Models\Newsletter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

/**
 * The metrics of each newsletter of a client, for the newsletter list.
 *
 * Most opens, clicks and bounces come in the first days after the send. The
 * metrics of an old newsletter come from the cache, and the metrics of the
 * other newsletters are live.
 */
class NewsletterListMetrics
{
    private const LIVE_DAYS = 7;

    private const CACHE_HOURS = 24;

    private const FIELDS = ['total', 'sent', 'open_rate', 'click_rate', 'unsubscribe_rate'];

    /**
     * @return array<int, array<string, int|float|null>> The metrics for each newsletter id.
     */
    public function forClient(int $clientId): array
    {
        [$old, $live] = Newsletter::query()
            ->where('client_id', $clientId)
            ->orderBy('id')
            ->get(['id', 'status', 'sent_at', 'updated_at'])
            ->partition(fn (Newsletter $newsletter): bool => $this->isOld($newsletter));

        $oldIds = $old->modelKeys();

        // The key has the ids, so a newsletter that becomes old gets into the cache with its last metrics.
        $cached = Cache::remember(
            "newsletter-list-metrics:{$clientId}:".md5(implode(',', $oldIds)),
            now()->addHours(self::CACHE_HOURS),
            fn (): array => $this->metrics($oldIds),
        );

        return $cached + $this->metrics($live->modelKeys());
    }

    /**
     * A failed newsletter can have no `sent_at`. Its last change is then the end of the send.
     */
    private function isOld(Newsletter $newsletter): bool
    {
        return ! in_array($newsletter->status, NewsletterStatus::unfinished(), true)
            && ($newsletter->sent_at ?? $newsletter->updated_at)->lt(now()->subDays(self::LIVE_DAYS));
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array<string, int|float|null>>
     */
    private function metrics(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Newsletter::query()
            ->whereKey($ids)
            ->withMetricsCounts($ids)
            ->get()
            ->mapWithKeys(fn (Newsletter $newsletter): array => [
                $newsletter->id => Arr::only((new NewsletterResource($newsletter))->metrics(), self::FIELDS),
            ])
            ->all();
    }
}
