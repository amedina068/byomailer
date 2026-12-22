<?php

namespace Tests\Feature;

use App\Models\Sequence;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Services\SsrfGuard;
use App\Services\VisualAutomationStatusService;
use App\Support\Webhooks\VisualAutomationWebhookSecret;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The save, the activation and the delete rules of the webhook,
 * set_attribute, remove_from_sequence, exit_automation and start_automation
 * actions.
 */
class VisualAutomationActionsValidationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The fake DNS of the tests, by host name.
     *
     * @var array<string, string|false>
     */
    private array $dns = [
        'hooks.example.com' => '93.184.216.34',
        'internal.example.com' => '10.0.0.5',
        'loopback.example.com' => '127.0.0.1',
        'metadata.example.com' => '169.254.169.254',
        'nowhere.example.com' => false,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $guard = new SsrfGuard;
        $guard->setDnsResolver(fn (string $host): string|false => $this->dns[$host] ?? false);
        $this->app->instance(SsrfGuard::class, $guard);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function workflow(array $data): array
    {
        return [
            'nodes' => [
                ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'tag_added']],
                ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 200], 'data' => $data],
            ],
            'edges' => [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'action-1']],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function store(User $user, array $data): TestResponse
    {
        return $this->actingAs($user)
            ->from(route('visual-automations.create'))
            ->post(route('visual-automations.store'), ['name' => 'Flow', 'workflow' => self::workflow($data)]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function update(VisualAutomation $automation, array $data): TestResponse
    {
        return $this->actingAs($automation->user)
            ->from(route('visual-automations.show', $automation))
            ->put(route('visual-automations.update', $automation), ['name' => 'Flow', 'workflow' => self::workflow($data)]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function draft(User $user, array $data = ['action_type' => 'exit_automation']): VisualAutomation
    {
        return VisualAutomation::factory()->for($user)->create(['workflow' => self::workflow($data)]);
    }

    // Accept

    public function test_store_accepts_each_new_action(): void
    {
        $user = User::factory()->create();
        $sequence = Sequence::factory()->for($user)->create();
        $target = $this->draft($user);

        $actions = [
            ['action_type' => 'webhook', 'url' => 'https://hooks.example.com/in'],
            ['action_type' => 'set_attribute', 'attribute_key' => 'plan', 'attribute_value' => 'pro'],
            ['action_type' => 'remove_from_sequence', 'value' => $sequence->id],
            ['action_type' => 'exit_automation'],
            ['action_type' => 'start_automation', 'value' => $target->id],
        ];

        foreach ($actions as $data) {
            $this->store($user, $data)->assertSessionHasNoErrors();
        }

        $this->assertSame(count($actions) + 1, VisualAutomation::query()->withoutGlobalScopes()->count());
    }

    // webhook

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badWebhookUrls(): array
    {
        return [
            'missing' => [null],
            'http' => ['http://hooks.example.com/in'],
            'not a url' => ['hooks.example.com/in'],
            'private range' => ['https://internal.example.com/in'],
            'loopback' => ['https://loopback.example.com/in'],
            'metadata address' => ['https://metadata.example.com/latest'],
            'loopback literal' => ['https://127.0.0.1/in'],
            'ipv6 literal' => ['https://[::1]/in'],
            'no dns record' => ['https://nowhere.example.com/in'],
            'too long' => ['https://hooks.example.com/'.str_repeat('a', 2048)],
            'not a string' => [['https://hooks.example.com/in']],
        ];
    }

    #[DataProvider('badWebhookUrls')]
    public function test_store_rejects_an_unsafe_or_missing_webhook_url(mixed $url): void
    {
        $user = User::factory()->create();

        $this->store($user, ['action_type' => 'webhook', 'url' => $url])
            ->assertSessionHasErrors('workflow.nodes.1.data.url');

        $this->assertDatabaseCount('visual_automations', 0);
    }

    public function test_activation_checks_the_webhook_address_again(): void
    {
        $user = User::factory()->create();
        $automation = $this->draft($user, ['action_type' => 'webhook', 'url' => 'https://hooks.example.com/in']);
        $this->dns['hooks.example.com'] = '10.1.2.3';

        $this->actingAsTenant($user->client_id);
        $problems = app(VisualAutomationStatusService::class)->activationProblems($automation);

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('Step 2 (Action)', $problems[0]);
        $this->assertStringContainsString('public https address', $problems[0]);
    }

    // set_attribute

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function badAttributes(): array
    {
        return [
            'missing key' => [['attribute_value' => 'pro'], 'attribute_key'],
            'blank key' => [['attribute_key' => '   ', 'attribute_value' => 'pro'], 'attribute_key'],
            'reserved email key' => [['attribute_key' => 'email', 'attribute_value' => 'x'], 'attribute_key'],
            'reserved name key' => [['attribute_key' => 'Name', 'attribute_value' => 'x'], 'attribute_key'],
            'long key' => [['attribute_key' => str_repeat('k', 256), 'attribute_value' => 'pro'], 'attribute_key'],
            'missing value' => [['attribute_key' => 'plan'], 'attribute_value'],
            'long value' => [['attribute_key' => 'plan', 'attribute_value' => str_repeat('v', 256)], 'attribute_value'],
            'array value' => [['attribute_key' => 'plan', 'attribute_value' => ['pro']], 'attribute_value'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('badAttributes')]
    public function test_store_rejects_a_bad_attribute(array $data, string $field): void
    {
        $user = User::factory()->create();

        $this->store($user, ['action_type' => 'set_attribute', ...$data])
            ->assertSessionHasErrors("workflow.nodes.1.data.{$field}");
    }

    // remove_from_sequence

    public function test_remove_from_sequence_needs_a_sequence(): void
    {
        $user = User::factory()->create();

        $this->store($user, ['action_type' => 'remove_from_sequence'])
            ->assertSessionHasErrors('workflow.nodes.1.data.value');
    }

    public function test_remove_from_sequence_rejects_a_sequence_of_another_client(): void
    {
        $user = User::factory()->create();
        $otherSequence = Sequence::factory()->for(User::factory())->create();

        $this->store($user, ['action_type' => 'remove_from_sequence', 'value' => $otherSequence->id])
            ->assertSessionHasErrors('workflow.nodes');

        $this->assertDatabaseCount('visual_automations', 0);
    }

    public function test_remove_from_sequence_rejects_a_deleted_sequence(): void
    {
        $user = User::factory()->create();
        $sequence = Sequence::factory()->for($user)->create();
        $automation = $this->draft($user, ['action_type' => 'remove_from_sequence', 'value' => $sequence->id]);
        $sequence->delete();

        $this->actingAsTenant($user->client_id);
        $problems = app(VisualAutomationStatusService::class)->activationProblems($automation);

        $this->assertContains('One or more selected sequences are deleted or do not belong to your account.', $problems);
    }

    // exit_automation

    public function test_exit_automation_needs_no_value(): void
    {
        $user = User::factory()->create();

        $this->store($user, ['action_type' => 'exit_automation'])->assertSessionHasNoErrors();
    }

    // start_automation

    public function test_start_automation_needs_an_automation(): void
    {
        $user = User::factory()->create();

        $this->store($user, ['action_type' => 'start_automation'])
            ->assertSessionHasErrors('workflow.nodes.1.data.value');
    }

    public function test_start_automation_rejects_an_automation_of_another_client(): void
    {
        $user = User::factory()->create();
        $foreign = $this->draft(User::factory()->create());

        $this->store($user, ['action_type' => 'start_automation', 'value' => $foreign->id])
            ->assertSessionHasErrors('workflow.nodes');

        $this->assertDatabaseCount('visual_automations', 1);
    }

    public function test_start_automation_rejects_its_own_automation(): void
    {
        $user = User::factory()->create();
        $automation = $this->draft($user);

        $this->update($automation, ['action_type' => 'start_automation', 'value' => $automation->id])
            ->assertSessionHasErrors('workflow.nodes.1.data.value');

        $this->assertSame('exit_automation', $automation->fresh()->workflow['nodes'][1]['data']['action_type']);
    }

    public function test_activation_rejects_a_start_of_its_own_automation(): void
    {
        $user = User::factory()->create();
        $automation = $this->draft($user);
        $automation->update(['workflow' => self::workflow(['action_type' => 'start_automation', 'value' => $automation->id])]);

        $this->actingAsTenant($user->client_id);
        $problems = app(VisualAutomationStatusService::class)->activationProblems($automation);

        $this->assertSame(['Step 2 (Action): An automation cannot start itself. Select another automation.'], $problems);
    }

    public function test_activation_accepts_a_draft_target(): void
    {
        $user = User::factory()->create();
        $target = $this->draft($user);
        $automation = $this->draft($user, ['action_type' => 'start_automation', 'value' => $target->id]);

        $this->actingAsTenant($user->client_id);
        $this->assertSame([], app(VisualAutomationStatusService::class)->activationProblems($automation));
    }

    public function test_activation_rejects_a_deleted_target(): void
    {
        $user = User::factory()->create();
        $target = $this->draft($user);
        $automation = $this->draft($user, ['action_type' => 'start_automation', 'value' => $target->id]);
        $target->delete();

        $this->actingAsTenant($user->client_id);
        $problems = app(VisualAutomationStatusService::class)->activationProblems($automation);

        $this->assertContains('One or more selected automations are deleted or do not belong to your account.', $problems);
    }

    // The delete guard

    public function test_delete_refuses_an_automation_that_another_automation_starts(): void
    {
        $user = User::factory()->create();
        $target = $this->draft($user);
        $starter = $this->draft($user, ['action_type' => 'start_automation', 'value' => $target->id]);

        $this->actingAs($user)
            ->from(route('visual-automations.index'))
            ->delete(route('visual-automations.destroy', $target))
            ->assertSessionHasErrors(['automation' => "These items use the automation: visual automation \"{$starter->name}\" (#{$starter->id}). Remove the automation from them, then delete the automation."]);

        $this->assertModelExists($target);
    }

    public function test_delete_ignores_a_reference_of_another_client(): void
    {
        $user = User::factory()->create();
        $target = $this->draft($user);
        $this->draft(User::factory()->create(), ['action_type' => 'start_automation', 'value' => $target->id]);

        $this->actingAs($user)
            ->delete(route('visual-automations.destroy', $target))
            ->assertRedirect(route('visual-automations.index'));

        $this->assertModelMissing($target);
    }

    // The builder catalog

    public function test_the_builder_lists_the_other_automations_of_the_client_and_the_signing_secret(): void
    {
        $user = User::factory()->create();
        $automation = $this->draft($user);
        $other = $this->draft($user);
        $this->draft(User::factory()->create());

        $this->actingAs($user)
            ->get(route('visual-automations.show', $automation))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('automations', 1)
                ->where('automations.0.id', $other->id)
                ->where('automations.0.status', 'draft')
                ->where('webhookSecret', VisualAutomationWebhookSecret::for($automation->id)));
    }
}
