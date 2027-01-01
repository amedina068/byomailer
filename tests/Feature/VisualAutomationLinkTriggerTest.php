<?php

namespace Tests\Feature;

use App\Jobs\ProcessSesEventJob;
use App\Mcp\Servers\ByoMailerServer;
use App\Mcp\Tools\CreateVisualAutomationTool;
use App\Mcp\Tools\ViewVisualAutomationOptionsTool;
use App\Mcp\Tools\VisualAutomationDetailsTool;
use App\Models\Contact;
use App\Models\ContactMail;
use App\Models\Newsletter;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use App\Support\Tenant;
use App\Support\VisualAutomationLinkTriggerRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsSesNotifications;
use Tests\TestCase;

class VisualAutomationLinkTriggerTest extends TestCase
{
    use BuildsSesNotifications;
    use RefreshDatabase;

    public function test_the_builder_saves_a_link_trigger_with_its_link_name(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user)->create();

        $this->actingAs($user)
            ->post(route('visual-automations.store'), ['name' => 'Clicked', 'workflow' => $this->workflow(['link_name' => 'Black Friday'], $tag->id)])
            ->assertSessionHasNoErrors();

        $trigger = VisualAutomation::query()->sole()->triggerNode();
        $this->assertSame('link_clicked', $trigger['data']['trigger_type']);
        $this->assertSame('Black Friday', $trigger['data']['link_name']);
    }

    public function test_a_link_trigger_needs_a_name_with_a_letter_or_a_digit(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user)->create();

        foreach ([[], ['link_name' => ''], ['link_name' => '!!!']] as $data) {
            $this->actingAs($user)
                ->post(route('visual-automations.store'), ['name' => 'Broken', 'workflow' => $this->workflow($data, $tag->id)])
                ->assertSessionHasErrors(['workflow.nodes.0.data.link_name' => VisualAutomationLinkTriggerRules::NAME_MESSAGE]);
        }

        $this->assertDatabaseCount('visual_automations', 0);
    }

    public function test_a_link_name_has_at_most_100_characters(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user)->create();

        $this->actingAs($user)
            ->post(route('visual-automations.store'), ['name' => 'Broken', 'workflow' => $this->workflow(['link_name' => str_repeat('a', 101)], $tag->id)])
            ->assertSessionHasErrors(['workflow.nodes.0.data.link_name' => 'A link name can have at most 100 characters.']);
    }

    public function test_only_the_link_trigger_can_have_a_link_name(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user)->create();
        $workflow = $this->workflow(['link_name' => 'sale'], $tag->id);
        $workflow['nodes'][1]['data']['link_name'] = 'sale';

        $this->actingAs($user)
            ->post(route('visual-automations.store'), ['name' => 'Broken', 'workflow' => $workflow])
            ->assertSessionHasErrors(['workflow.nodes.1.data.link_name' => VisualAutomationLinkTriggerRules::OWNER_MESSAGE]);
    }

    public function test_the_builder_receives_the_link_names_of_the_client_only(): void
    {
        $user = User::factory()->create();
        $teammate = User::factory()->teammateOf($user)->create();
        $this->newsletterWithHtml($user, '<a href="https://example.com" data-bm-link="Pricing">x</a>');
        $this->newsletterWithHtml($teammate, '<a href="https://example.com/sale" data-bm-link="black-friday">y</a>');
        $this->newsletterWithHtml(User::factory()->create(), '<a href="https://example.com" data-bm-link="foreign">z</a>');

        $this->actingAs($user)->get(route('visual-automations.create'))
            ->assertInertia(fn (Assert $page) => $page->where('linkNames', ['black-friday', 'pricing']));
    }

    public function test_a_click_on_the_named_link_enrolls_the_contact_through_the_link_trigger(): void
    {
        $user = User::factory()->create();
        $mail = $this->makeMail($user);
        $tag = Tag::factory()->for($user)->create();
        $automation = $this->liveAutomation($user, $this->twoEntryWorkflow($tag->id));

        ProcessSesEventJob::dispatchSync($this->sesNotification([$this->clickEvent($mail, 'black-friday')]));

        $enrollment = VisualAutomationEnrollment::query()->sole();
        $this->assertSame($automation->id, $enrollment->visual_automation_id);
        $this->assertSame($mail->contact_id, $enrollment->contact_id);
        $this->assertSame(['action-link'], $enrollment->steps()->pluck('node_id')->all());
    }

    public function test_a_click_on_another_link_or_an_unnamed_link_enrolls_no_contact(): void
    {
        $user = User::factory()->create();
        $mail = $this->makeMail($user);
        $this->liveAutomation($user, $this->workflow(['link_name' => 'black-friday'], Tag::factory()->for($user)->create()->id));

        ProcessSesEventJob::dispatchSync($this->sesNotification([$this->clickEvent($mail, 'pricing')]));
        $this->travel(1)->minutes();
        ProcessSesEventJob::dispatchSync($this->sesNotification([$this->clickEvent($mail, null)]));

        $this->assertDatabaseCount('visual_automation_enrollments', 0);
    }

    public function test_a_click_does_not_enroll_the_contact_in_the_automation_of_another_client(): void
    {
        $mail = $this->makeMail(User::factory()->create());
        $other = User::factory()->create();
        $this->liveAutomation($other, $this->workflow(['link_name' => 'black-friday'], Tag::factory()->for($other)->create()->id));

        ProcessSesEventJob::dispatchSync($this->sesNotification([$this->clickEvent($mail, 'black-friday')]));

        $this->assertDatabaseCount('visual_automation_enrollments', 0);
    }

    public function test_a_second_click_enrolls_again_only_when_the_automation_allows_re_entry(): void
    {
        $user = User::factory()->create();
        $mail = $this->makeMail($user);
        $tag = Tag::factory()->for($user)->create();
        $once = $this->liveAutomation($user, $this->workflow(['link_name' => 'black-friday'], $tag->id));
        $again = $this->liveAutomation($user, $this->workflow(['link_name' => 'black-friday'], $tag->id), ['reentry' => 'after_exit', 'reentry_wait_days' => 0]);

        ProcessSesEventJob::dispatchSync($this->sesNotification([$this->clickEvent($mail, 'black-friday')]));
        VisualAutomationEnrollment::query()->update(['status' => 'completed', 'active_contact_id' => null, 'completed_at' => now()]);
        $this->travel(1)->minutes();
        ProcessSesEventJob::dispatchSync($this->sesNotification([$this->clickEvent($mail, 'black-friday')]));

        $this->assertSame(1, VisualAutomationEnrollment::query()->where('visual_automation_id', $once->id)->count());
        $this->assertSame(2, VisualAutomationEnrollment::query()->where('visual_automation_id', $again->id)->count());
    }

    public function test_the_rest_api_saves_a_link_trigger_and_refuses_one_without_a_name(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user)->create();
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/visual-automations', ['name' => 'Clicked', 'workflow' => $this->workflow(['link_name' => 'black-friday'], $tag->id)])
            ->assertCreated()
            ->assertJsonPath('data.workflow.nodes.0.data.link_name', 'black-friday');

        $this->postJson('/api/v1/visual-automations', ['name' => 'Broken', 'workflow' => $this->workflow([], $tag->id)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['workflow.nodes.0.data.link_name']);
    }

    public function test_the_mcp_tools_create_describe_and_offer_the_link_trigger(): void
    {
        $user = User::factory()->create();
        $tag = Tag::factory()->for($user)->create();
        $this->newsletterWithHtml($user, '<a href="https://example.com" data-bm-link="Pricing">x</a>');

        ByoMailerServer::actingAs($user)->tool(ViewVisualAutomationOptionsTool::class, [])
            ->assertOk()
            ->assertSee(['link_clicked', '"link_name"', 'data-bm-link', '"link_names":["pricing"]']);

        ByoMailerServer::actingAs($user)->tool(CreateVisualAutomationTool::class, [
            'name' => 'Pricing clickers',
            'workflow' => $this->workflow(['link_name' => 'pricing'], $tag->id),
        ])->assertOk();

        $automation = VisualAutomation::query()->sole();

        ByoMailerServer::actingAs($user)->tool(VisualAutomationDetailsTool::class, ['visual_automation_id' => $automation->id])
            ->assertOk()
            ->assertSee('When a contact clicks the link named \"pricing\"');
    }

    private function makeMail(User $user): ContactMail
    {
        return ContactMail::factory()
            ->for(Contact::factory()->for($user))
            ->for(Newsletter::factory()->for($user), 'mailable')
            ->create(['status' => 'delivered']);
    }

    /**
     * @return array<string, mixed>
     */
    private function clickEvent(ContactMail $mail, ?string $linkName): array
    {
        return [
            'eventType' => 'Click',
            'mail' => ['tags' => ['contact_mail_id' => [(string) $mail->id]]],
            'click' => array_filter([
                'timestamp' => now()->toISOString(),
                'link' => 'https://example.com/sale',
                'linkTags' => $linkName === null ? null : ['bm_link' => [$linkName]],
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $workflow
     * @param  array<string, mixed>  $attributes
     */
    private function liveAutomation(User $user, array $workflow, array $attributes = []): VisualAutomation
    {
        return VisualAutomation::factory()->for($user)->live()->create(['workflow' => $workflow, ...$attributes]);
    }

    private function newsletterWithHtml(User $user, string $html): void
    {
        Tenant::run($user->client_id, fn () => Newsletter::factory()->for($user)->create()->message->update(['html_content' => $html]));
    }

    /**
     * @param  array<string, mixed>  $triggerData
     * @return array<string, mixed>
     */
    private function workflow(array $triggerData, int $tagId): array
    {
        return [
            'nodes' => [
                ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'link_clicked', ...$triggerData]],
                ['id' => 'action-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 100], 'data' => ['action_type' => 'add_tag', 'value' => $tagId]],
            ],
            'edges' => [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'action-1']],
        ];
    }

    /**
     * A tag trigger and a link trigger, each with its own path.
     *
     * @return array<string, mixed>
     */
    private function twoEntryWorkflow(int $tagId): array
    {
        return [
            'nodes' => [
                ['id' => 'trigger-tag', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'tag_added', 'value' => $tagId]],
                ['id' => 'action-tag', 'type' => 'action', 'position' => ['x' => 0, 'y' => 100], 'data' => ['action_type' => 'add_tag', 'value' => $tagId]],
                ['id' => 'trigger-link', 'type' => 'trigger', 'position' => ['x' => 300, 'y' => 0], 'data' => ['trigger_type' => 'link_clicked', 'link_name' => 'Black Friday']],
                ['id' => 'action-link', 'type' => 'action', 'position' => ['x' => 300, 'y' => 100], 'data' => ['action_type' => 'add_tag', 'value' => $tagId]],
            ],
            'edges' => [
                ['id' => 'edge-tag', 'source' => 'trigger-tag', 'target' => 'action-tag'],
                ['id' => 'edge-link', 'source' => 'trigger-link', 'target' => 'action-link'],
            ],
        ];
    }
}
