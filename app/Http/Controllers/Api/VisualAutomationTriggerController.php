<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\VisualAutomation;
use App\Services\VisualAutomationEngine;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Visual automations', 'A visual automation is a workflow of triggers, actions, delays and conditions. A trigger starts the workflow for a contact. A workflow can have 1 to 5 triggers.', weight: 13)]
class VisualAutomationTriggerController extends Controller
{
    /**
     * Start a visual automation for a contact.
     *
     * Starts the automation for one contact through the API trigger of the
     * workflow. Send the id of the contact in `contact_id` or the exact email
     * in `email`. The contact starts at the steps after the API trigger. If
     * the workflow has more than one API trigger, the first one starts.
     * The re-entry setting of the automation decides if a contact can enter
     * it again. If the contact is in the automation now, or the setting does
     * not let it enter again, the response is 200 and `enrolled` is false.
     * The automation
     * must be live and must have an API trigger, or the response is 422.
     * The limit is 60 requests each minute for each user.
     */
    #[Response(201, description: 'The contact is enrolled now.', type: 'array{data: array{enrolled: true, enrollment_id: int, contact_id: int, visual_automation_id: int}}')]
    #[Response(200, description: 'The contact is in the automation, or the re-entry setting does not let it enter again now. Nothing changed. `enrollment_id` is the newest enrollment of the contact.', type: 'array{data: array{enrolled: false, enrollment_id: int|null, contact_id: int, visual_automation_id: int}}')]
    #[Response(422, description: 'The automation is not live or has no API trigger (`visual_automation`). No contact of your account has this id or email, or the contact is unsubscribed (`contact_id`, `email`).', type: 'array{message: string, errors: array{visual_automation?: list<string>, contact_id?: list<string>, email?: list<string>}}')]
    public function __invoke(Request $request, int $visualAutomationId, VisualAutomationEngine $engine): JsonResponse
    {
        $validated = $request->validate([
            /** The id of the contact. Send `contact_id` or `email`, not both. */
            'contact_id' => ['required_without:email', 'prohibits:email', 'integer'],
            /** The exact email of the contact. Send `contact_id` or `email`, not both. */
            'email' => ['required_without:contact_id', 'string', 'email', 'max:255'],
        ]);

        $automation = VisualAutomation::query()->findOrFail($visualAutomationId);
        $trigger = $this->apiTrigger($automation);
        $contact = $this->findContact($validated);

        $enrollment = $engine->enroll($automation, $contact, $trigger);
        $enrolled = $enrollment !== null;
        $enrollment ??= $automation->enrollments()->where('contact_id', $contact->id)->latest('id')->first();

        return response()->json([
            'data' => [
                'enrolled' => $enrolled,
                'enrollment_id' => $enrollment?->id,
                'contact_id' => $contact->id,
                'visual_automation_id' => $automation->id,
            ],
        ], $enrolled ? 201 : 200);
    }

    /**
     * The first API trigger of the live automation.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function apiTrigger(VisualAutomation $automation): array
    {
        if ($automation->status !== VisualAutomation::STATUS_LIVE) {
            throw ValidationException::withMessages([
                'visual_automation' => 'The automation is not live. Set it live, then try again.',
            ]);
        }

        return $automation->matchingTrigger('api') ?? throw ValidationException::withMessages([
            'visual_automation' => 'The automation has no API trigger. Add an API trigger to the workflow, then try again.',
        ]);
    }

    /**
     * @param  array{contact_id?: int|string, email?: string}  $validated
     *
     * @throws ValidationException
     */
    private function findContact(array $validated): Contact
    {
        $field = isset($validated['contact_id']) ? 'contact_id' : 'email';

        $contact = $field === 'contact_id'
            ? Contact::query()->find((int) $validated['contact_id'])
            : Contact::query()->where('email', $validated['email'])->orderBy('id')->first();

        if ($contact === null) {
            throw ValidationException::withMessages([
                $field => $field === 'contact_id' ? 'No contact of your account has this id.' : 'No contact of your account has this email.',
            ]);
        }

        if ($contact->unsubscribed_at !== null) {
            throw ValidationException::withMessages([
                $field => 'The contact is unsubscribed. An automation cannot start for it.',
            ]);
        }

        return $contact;
    }
}
