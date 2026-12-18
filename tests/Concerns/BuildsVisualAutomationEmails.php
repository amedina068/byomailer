<?php

namespace Tests\Concerns;

use App\Models\Contact;
use App\Models\Tag;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEmail;
use App\Services\UserMailerFactory;
use Illuminate\Contracts\Mail\Mailer as MailerContract;
use Illuminate\Mail\PendingMail;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Throwable;

/**
 * Builds a live visual automation with a send_email node "email-1" and an
 * add_tag node "tag-1" after it, and fakes the mailer of the account.
 */
trait BuildsVisualAutomationEmails
{
    /**
     * @return array{user: User, automation: VisualAutomation, email: VisualAutomationEmail, contact: Contact, tag: Tag}
     */
    protected function automationWithEmail(string $status = VisualAutomation::STATUS_LIVE): array
    {
        $user = User::factory()->create();
        $this->actingAsTenant($user->client_id);

        $automation = VisualAutomation::factory()->for($user)->create(['status' => $status]);
        $email = VisualAutomationEmail::factory()->for($automation)->create(['node_id' => 'email-1']);
        $tag = Tag::factory()->for($user)->create();

        $automation->update(['workflow' => $this->emailWorkflow($email->id, $tag->id)]);

        return [
            'user' => $user,
            'automation' => $automation,
            'email' => $email,
            'contact' => Contact::factory()->for($user)->create(),
            'tag' => $tag,
        ];
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, string>>}
     */
    protected function emailWorkflow(?int $emailId, ?int $tagId = null): array
    {
        $nodes = [
            ['id' => 'trigger-1', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => ['trigger_type' => 'api']],
            ['id' => 'email-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 200], 'data' => ['action_type' => 'send_email', 'value' => $emailId]],
        ];
        $edges = [['id' => 'edge-1', 'source' => 'trigger-1', 'target' => 'email-1']];

        if ($tagId !== null) {
            $nodes[] = ['id' => 'tag-1', 'type' => 'action', 'position' => ['x' => 0, 'y' => 400], 'data' => ['action_type' => 'add_tag', 'value' => $tagId]];
            $edges[] = ['id' => 'edge-2', 'source' => 'email-1', 'target' => 'tag-1'];
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /**
     * Send through the mail fake, or throw the given error on each send.
     */
    protected function fakeEmailSends(?Throwable $failure = null): void
    {
        Mail::fake();

        $factory = Mockery::mock(UserMailerFactory::class);
        $factory->shouldReceive('mailerFor')->andReturnUsing(function () use ($failure): PendingMail {
            if ($failure === null) {
                return new PendingMail(Mail::getFacadeRoot());
            }

            $mailer = Mockery::mock(MailerContract::class);
            $mailer->shouldReceive('send')->andThrow($failure);

            return new PendingMail($mailer);
        });

        $this->app->instance(UserMailerFactory::class, $factory);
    }
}
