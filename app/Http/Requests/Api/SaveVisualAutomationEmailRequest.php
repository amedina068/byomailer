<?php

namespace App\Http\Requests\Api;

use App\Models\VisualAutomationEmail;
use App\Rules\ContentFieldRules;
use App\Support\EmailMarkdown;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The email of a send_email node from the REST API. A field that the
 * request does not send keeps its value.
 */
class SaveVisualAutomationEmailRequest extends FormRequest
{
    private const FIELDS = ['subject', 'preview_text', 'html_content', 'markdown_content', 'email_identity_id'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $stored = VisualAutomationEmail::storedMessage((int) $this->route('visualAutomationId'), (string) $this->route('nodeId'));

        return [
            'subject' => ['sometimes', 'nullable', 'string', 'max:255', ...ContentFieldRules::subject($stored?->subject)],
            'preview_text' => ['sometimes', 'nullable', 'string', 'max:255', ...ContentFieldRules::previewText($stored?->preview_text)],
            'html_content' => ['sometimes', 'nullable', 'string', 'max:524288', ...ContentFieldRules::htmlBody($stored?->html_content, templated: true)],
            'markdown_content' => EmailMarkdown::rules('markdown_content', $stored?->html_content),
            'email_identity_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('email_identities', 'id')->where('client_id', $this->user()?->client_id),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! collect(self::FIELDS)->contains(fn (string $field): bool => $this->has($field))) {
                $validator->errors()->add('fields', 'At least one field must be provided.');
            }
        });
    }

    /**
     * The changes for SaveVisualAutomationEmail. Markdown becomes HTML.
     *
     * @return array{subject?: ?string, preview_text?: ?string, email_identity_id?: ?int, html_content?: ?string}
     */
    public function changes(): array
    {
        $data = EmailMarkdown::resolve($this->validated());

        if (array_key_exists('email_identity_id', $data)) {
            $data['email_identity_id'] = $data['email_identity_id'] === null ? null : (int) $data['email_identity_id'];
        }

        return array_intersect_key($data, array_flip(['subject', 'preview_text', 'html_content', 'email_identity_id']));
    }
}
