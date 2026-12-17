<?php

namespace App\Http\Controllers;

use App\Models\ContactAttribute;
use App\Models\MailList;
use App\Models\Segment;
use App\Models\Tag;
use App\Models\Topic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The picker choices of the condition dialog in the email editor. The JSON
 * holds names and ids only: no contact data, no attribute values, no counts.
 */
class ConditionOptionsController extends Controller
{
    public const MAX_ATTRIBUTE_KEYS = 500;

    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'tags' => Tag::query()->orderBy('name')->get(['name']),
            'lists' => MailList::query()->orderBy('name')->get(['id', 'name']),
            'topics' => Topic::query()
                ->with('list:id,name')
                ->orderBy('name')
                ->get(['id', 'name', 'list_id'])
                ->map(fn (Topic $topic): array => [
                    'id' => $topic->id,
                    'name' => $topic->name,
                    'list_name' => $topic->list?->name,
                ]),
            'attribute_keys' => ContactAttribute::query()
                ->distinct()
                ->orderBy('name')
                ->limit(self::MAX_ATTRIBUTE_KEYS)
                ->pluck('name'),
            'segments' => Segment::query()
                ->where('client_id', $request->user()->client_id)
                ->orderBy('name')
                ->get(['id', 'name', 'archived_at'])
                ->map(fn (Segment $segment): array => [
                    'id' => $segment->id,
                    'name' => $segment->name,
                    'archived' => $segment->archived_at !== null,
                ]),
        ]);
    }
}
