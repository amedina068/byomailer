<?php

namespace App\Console\Commands;

use App\Enums\NewsletterStatus;
use App\Models\MailList;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\SequenceStep;
use App\Models\VisualAutomationEmail;
use App\Support\Liquid;
use App\Support\Tenant;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class LiquidCheckCommand extends Command
{
    protected $signature = 'messages:liquid-check';

    protected $description = 'List the unsent messages that have Liquid code, with what to do for each (read-only)';

    /**
     * Read each unsent message as its own client. Only the root query
     * removes the client scope. The relations of a message (client, blocks
     * and template) load inside `Tenant::run()`.
     */
    public function handle(): int
    {
        $found = false;

        Message::withoutGlobalScopes()
            ->where(function (Builder $query): void {
                $query->whereHasMorph(
                    'messageable',
                    Newsletter::class,
                    fn (Builder $newsletter): Builder => $newsletter->withoutGlobalScopes()
                        ->whereNotIn('status', [NewsletterStatus::Sent, NewsletterStatus::Failed]),
                )->orWhereIn('messageable_type', [SequenceStep::class, MailList::class, VisualAutomationEmail::class]);
            })
            ->lazyById(200)
            ->each(function (Message $message) use (&$found): void {
                $result = Tenant::run($message->client_id, fn (): ?string => $this->result($message));

                if ($result !== null) {
                    $found = true;
                    $this->line("Client {$message->client_id}, ".class_basename($message->messageable_type)." {$message->messageable_id}: {$result}");
                }
            });

        if (! $found) {
            $this->line('Each unsent message uses plain {{ variable }} placeholders only: no action.');
        }

        return self::SUCCESS;
    }

    private function result(Message $message): ?string
    {
        if ($message->usesLiquid()) {
            return 'Renders with Liquid: no action if you want that.';
        }

        if ($message->legacy_placeholders) {
            return 'Sends as before. Liquid starts after you change the content.';
        }

        $content = implode("\n", array_map(strval(...), [$message->subject, $message->preview_text, $message->html_content, $message->text_content]));

        return Liquid::isPlain($content) ? null : 'Sends as before: no action, fix on the next save.';
    }
}
