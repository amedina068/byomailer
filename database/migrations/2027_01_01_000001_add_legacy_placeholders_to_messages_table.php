<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CONTENT_COLUMNS = ['subject', 'preview_text', 'html_content', 'text_content', 'template_slot_content'];

    /**
     * Before this release, `{% if %}` and `{{ name | upcase }}` were only text
     * in an email. A stored message that has such text keeps the old
     * replacement, so each stored email sends and shows the same as before.
     * A change of its content turns on Liquid (see `Message::booted()`).
     *
     * A message with only `{{ name }}` placeholders needs no mark, because its
     * output is the same with and without Liquid. The migration can run again
     * after it stops.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('messages', 'legacy_placeholders')) {
            Schema::table('messages', fn (Blueprint $table) => $table->boolean('legacy_placeholders')->default(false));
        }

        $clientBlocks = [];

        DB::table('messages')
            ->select(['id', 'client_id', 'email_template_id', ...self::CONTENT_COLUMNS])
            ->chunkById(200, function (Collection $messages) use (&$clientBlocks): void {
                $templates = DB::table('email_templates')
                    ->whereIn('id', $messages->pluck('email_template_id')->filter()->unique())
                    ->pluck('html_content', 'id');

                $marked = $messages->filter(function (object $message) use ($templates, &$clientBlocks): bool {
                    $content = implode("\n", [
                        ...array_map(fn (string $column): string => (string) $message->{$column}, self::CONTENT_COLUMNS),
                        (string) ($templates[$message->email_template_id] ?? ''),
                    ]);

                    if (str_contains($content, 'block.')) {
                        $content .= "\n".($clientBlocks[$message->client_id] ??= DB::table('blocks')
                            ->where('client_id', $message->client_id)
                            ->pluck('html_content')
                            ->implode("\n"));
                    }

                    return $this->hasMoreThanPlaceholders($content);
                });

                DB::table('messages')->whereIn('id', $marked->pluck('id'))->update(['legacy_placeholders' => true]);
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('messages', 'legacy_placeholders')) {
            Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('legacy_placeholders'));
        }
    }

    private function hasMoreThanPlaceholders(string $content): bool
    {
        $rest = preg_replace('/\{\{\s*[A-Za-z0-9_.-]+\s*\}\}/', '', $content);

        return $rest === null || str_contains($rest, '{%') || str_contains($rest, '{{');
    }
};
