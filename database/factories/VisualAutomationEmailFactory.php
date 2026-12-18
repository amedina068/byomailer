<?php

namespace Database\Factories;

use App\Enums\IdentityStatus;
use App\Models\EmailIdentity;
use App\Models\Message;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEmail;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VisualAutomationEmail>
 */
class VisualAutomationEmailFactory extends Factory
{
    /**
     * The email gets the client of its automation. After it is created, it
     * gets a message with a verified sender of the same client, like the
     * builder makes it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'visual_automation_id' => VisualAutomation::factory(),
            'client_id' => fn (array $attributes) => VisualAutomation::withoutGlobalScopes()
                ->whereKey($attributes['visual_automation_id'])
                ->value('client_id'),
            'node_id' => 'email-'.fake()->unique()->numberBetween(1, 1_000_000),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (VisualAutomationEmail $email): void {
            $automation = VisualAutomation::withoutGlobalScopes()->findOrFail($email->visual_automation_id);

            $identity = EmailIdentity::factory()->create([
                'user_id' => $automation->user_id,
                'client_id' => $automation->client_id,
                'identity_status' => IdentityStatus::Verified,
            ]);

            Message::factory()->create([
                'user_id' => $automation->user_id,
                'client_id' => $automation->client_id,
                'email_identity_id' => $identity->id,
                'from_email' => $identity->email,
                'from_name' => $identity->name,
                'messageable_type' => VisualAutomationEmail::class,
                'messageable_id' => $email->id,
            ]);
        });
    }
}
