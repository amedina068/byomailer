<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use Database\Factories\VisualAutomationEmailFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * The email of one send_email node of a visual automation. The workflow
 * node keeps the id of this record in `data.value`. The subject, the sender
 * and the body are in the Message.
 *
 * @property int $id
 * @property int $client_id
 * @property int $visual_automation_id
 * @property string $node_id
 * @property Message|null $message
 */
class VisualAutomationEmail extends Model
{
    /** @use HasFactory<VisualAutomationEmailFactory> */
    use BelongsToClient, HasFactory;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return BelongsTo<VisualAutomation, $this>
     */
    public function visualAutomation(): BelongsTo
    {
        return $this->belongsTo(VisualAutomation::class);
    }

    /**
     * @return MorphOne<Message, $this>
     */
    public function message(): MorphOne
    {
        return $this->morphOne(Message::class, 'messageable');
    }

    /**
     * The message that the node has now, or null for a new node. The save
     * rules keep the Liquid errors that an old draft already has.
     */
    public static function storedMessage(int $visualAutomationId, string $nodeId): ?Message
    {
        return self::query()
            ->with('message')
            ->where('visual_automation_id', $visualAutomationId)
            ->where('node_id', $nodeId)
            ->first()
            ?->message;
    }

    /**
     * The subject is the name of the email in the node summaries.
     *
     * @return Attribute<string|null, never>
     */
    protected function name(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->message?->subject);
    }
}
