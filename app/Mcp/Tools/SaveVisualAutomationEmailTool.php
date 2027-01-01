<?php

namespace App\Mcp\Tools;

use App\Actions\SaveVisualAutomationEmail;
use App\Actions\UpdateVisualAutomation;
use App\Http\Resources\VisualAutomationEmailResource;
use App\Mcp\Concerns\DescribesMarkdownContent;
use App\Mcp\Concerns\HandlesVisualAutomations;
use App\Models\Message;
use App\Models\User;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEmail;
use App\Rules\ContentFieldRules;
use App\Support\EmailMarkdown;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Create or change the email of a send_email step of a draft visual automation of the authenticated account. Pass the node id of the step. The step does not have to be in the saved workflow yet. Only the fields you pass change. Send html_content or markdown_content, not both. Then put the returned "id" in the "value" of the send_email step and save the workflow with update-visual-automation. A live automation cannot be changed: pause it first with set-visual-automation-status. Before the automation goes live, the email needs a subject, content and a verified sender. Put {{ unsubscribe_url }} in the content.')]
class SaveVisualAutomationEmailTool extends Tool
{
    use DescribesMarkdownContent;
    use HandlesVisualAutomations;

    protected string $name = 'save-visual-automation-email';

    private const FIELDS = ['subject', 'preview_text', 'html_content', 'markdown_content', 'email_identity_id'];

    public function handle(Request $request, SaveVisualAutomationEmail $saveEmail): Response|ResponseFactory
    {
        /** @var User $user */
        $user = $request->user();

        $validator = Validator::make($request->all(), $this->rules($user, VisualAutomationEmail::storedMessage($request->integer('visual_automation_id'), (string) $request->string('node_id'))));

        if ($validator->fails()) {
            return Response::error("No change was saved. Fix these problems, then call this tool again:\n- ".implode("\n- ", $validator->errors()->all()));
        }

        $validated = $validator->validated();

        /** @var VisualAutomation|null $automation */
        $automation = VisualAutomation::query()->find($validated['visual_automation_id']);

        if ($automation === null) {
            return $this->visualAutomationNotFound($validated['visual_automation_id']);
        }

        if (array_intersect(self::FIELDS, array_keys($validated)) === []) {
            return Response::error('Pass at least one of these fields: '.implode(', ', self::FIELDS).'.');
        }

        try {
            $email = $saveEmail->handle($user, $automation, $validated['node_id'], $this->changes($validated));
        } catch (ValidationException) {
            return Response::error(UpdateVisualAutomation::LIVE_MESSAGE." Visual automation #{$automation->id} runs on contacts now, so no change was saved. Ask the user to confirm a pause, call set-visual-automation-status with status \"draft\", then call this tool again.");
        }

        return Response::structured([
            ...VisualAutomationEmailResource::make($email)->resolve(new HttpRequest),
            'message' => "Email #{$email->id} of step \"{$email->node_id}\" saved. Put {$email->id} in the \"value\" of that send_email step, then save the workflow with update-visual-automation.",
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(User $user, ?Message $stored): array
    {
        return [
            'visual_automation_id' => ['required', 'integer'],
            'node_id' => ['required', 'string', 'max:'.SaveVisualAutomationEmail::MAX_NODE_ID_LENGTH],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255', ...ContentFieldRules::subject($stored?->subject)],
            'preview_text' => ['sometimes', 'nullable', 'string', 'max:255', ...ContentFieldRules::previewText($stored?->preview_text)],
            'html_content' => ['sometimes', 'nullable', 'string', 'max:524288', ...ContentFieldRules::htmlBody($stored?->html_content, templated: true)],
            'markdown_content' => EmailMarkdown::rules('markdown_content', $stored?->html_content),
            'email_identity_id' => ['sometimes', 'nullable', 'integer', Rule::exists('email_identities', 'id')->where('client_id', $user->client_id)],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{subject?: ?string, preview_text?: ?string, email_identity_id?: ?int, html_content?: ?string}
     */
    private function changes(array $validated): array
    {
        $data = EmailMarkdown::resolve($validated);

        if (array_key_exists('email_identity_id', $data)) {
            $data['email_identity_id'] = $data['email_identity_id'] === null ? null : (int) $data['email_identity_id'];
        }

        return array_intersect_key($data, array_flip(['subject', 'preview_text', 'html_content', 'email_identity_id']));
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'visual_automation_id' => $schema->integer()
                ->description('Id of the visual automation. Use list-visual-automations to discover ids.')
                ->required(),
            'node_id' => $schema->string()
                ->description('The id of the send_email step in the workflow, for example "action-2".')
                ->required(),
            'subject' => $schema->string()->description('The subject line. {{ variable }} placeholders are allowed.'),
            'preview_text' => $schema->string()->description('The preview text that mail apps show after the subject.'),
            'html_content' => $schema->string()->description('The body of the email as HTML. Put {{ unsubscribe_url }} in a link.'),
            'markdown_content' => $this->markdownContentSchema($schema),
            'email_identity_id' => $schema->integer()->description('The id of the sender identity. Use list-email-identities-tool to find a verified one.'),
        ];
    }
}
