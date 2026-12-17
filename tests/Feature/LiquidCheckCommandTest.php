<?php

namespace Tests\Feature;

use App\Enums\NewsletterStatus;
use App\Models\Block;
use App\Models\Client;
use App\Models\Message;
use App\Models\Newsletter;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class LiquidCheckCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_each_unsent_liquid_message_of_each_client_in_its_own_tenant_and_changes_nothing(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $this->footer($userA, '<p>Footer A</p>');
        $this->footer($userB, '<p>Footer B</p>');

        $draftA = Newsletter::factory()->for($userA)->create();
        $this->content($draftA, '<p>{% if vip %}Gold{% endif %}</p>{{ block.footer }}');
        $sentA = Newsletter::factory()->for($userA)->create(['status' => NewsletterStatus::Sent]);
        $this->content($sentA, '<p>{% if vip %}Gold{% endif %}</p>');
        $plainA = Newsletter::factory()->for($userA)->create();
        $this->content($plainA, '<p>Hello {{ name }}</p>');
        $stepB = SequenceStep::factory()->for(Sequence::factory()->for($userB))->create();
        $this->content($stepB, '<p>{% if vip %}Gold</p>{{ block.footer }}');

        $tables = ['messages', 'newsletters', 'sequence_steps', 'blocks'];
        $before = $this->rows($tables);
        $loads = [];
        Event::listen('eloquent.retrieved: *', function (string $event, array $models) use (&$loads): void {
            $loads[] = [$models[0], Tenant::id()];
        });

        $exitCode = Artisan::call('messages:liquid-check');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertSame($before, $this->rows($tables));
        $this->assertSame([
            "Client {$userA->client_id}, Newsletter {$draftA->id}: Renders with Liquid: no action if you want that.",
            "Client {$userB->client_id}, SequenceStep {$stepB->id}: Sends as before: no action, fix on the next save.",
        ], array_values(array_filter(explode("\n", $output))));

        $relations = array_filter($loads, fn (array $load): bool => ! $load[0] instanceof Message);
        $this->assertEqualsCanonicalizing(
            [$userA->client_id, $userB->client_id],
            array_values(array_map(fn (array $load): int => $load[0]->id, array_filter($relations, fn (array $load): bool => $load[0] instanceof Client))),
        );

        foreach ($relations as [$model, $tenant]) {
            $this->assertSame($model instanceof Client ? $model->id : $model->client_id, $tenant, $model::class.' loaded outside its own tenant.');
        }
    }

    public function test_it_says_that_no_action_is_needed_when_each_unsent_message_is_plain(): void
    {
        $newsletter = Newsletter::factory()->for(User::factory())->create();
        $this->content($newsletter, '<p>Hello {{ name }}</p>');

        $this->artisan('messages:liquid-check')
            ->expectsOutput('Each unsent message uses plain {{ variable }} placeholders only: no action.')
            ->assertSuccessful();
    }

    private function footer(User $user, string $html): void
    {
        Block::factory()->create(['user_id' => $user->id, 'client_id' => $user->client_id, 'name' => 'footer', 'html_content' => $html]);
    }

    private function content(Model $owner, string $html): void
    {
        Message::withoutGlobalScopes()
            ->where('messageable_type', $owner::class)
            ->where('messageable_id', $owner->getKey())
            ->update(['html_content' => $html, 'text_content' => null, 'subject' => 'Hello']);
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, list<array<string, mixed>>>
     */
    private function rows(array $tables): array
    {
        return collect($tables)
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])
            ->all();
    }
}
