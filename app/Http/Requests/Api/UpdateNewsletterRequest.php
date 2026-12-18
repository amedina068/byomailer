<?php

namespace App\Http\Requests\Api;

use App\Enums\IdentityStatus;
use App\Http\Requests\Concerns\ReadsStoredNewsletterMessages;
use App\Http\Requests\Concerns\ValidatesNewsletterFilters;
use App\Http\Requests\Concerns\ValidatesProjectIds;
use App\Rules\ContentFieldRules;
use App\Rules\NotInPast;
use App\Support\EmailMarkdown;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateNewsletterRequest extends FormRequest
{
    use ReadsStoredNewsletterMessages;
    use ValidatesNewsletterFilters;
    use ValidatesProjectIds;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        [$a, $b] = $this->storedNewsletterMessages($this->route('newsletterId'));

        return [
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255', ...ContentFieldRules::subject($a?->subject)],
            'preview_text' => ['sometimes', 'nullable', 'string', 'max:255', ...ContentFieldRules::previewText($a?->preview_text)],
            'html_content' => ['sometimes', 'nullable', 'string', 'max:524288', ...ContentFieldRules::htmlBody($a?->html_content, templated: true)],
            'markdown_content' => EmailMarkdown::rules('markdown_content', $a?->html_content),
            'status' => ['sometimes', 'string', 'in:draft,live'],
            'scheduled_at' => ['required_if:status,live', 'prohibited_unless:status,live', 'nullable', 'date', new NotInPast],
            'email_identity_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('email_identities', 'id')
                    ->where('client_id', $this->user()?->client_id)
                    ->where('identity_status', IdentityStatus::Verified->value),
            ],
            'email_template_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('email_templates', 'id')
                    ->where('client_id', $this->user()?->client_id),
            ],
            'ab_test_enabled' => ['sometimes', 'boolean'],
            'subject_b' => ['sometimes', 'nullable', 'string', 'max:255', ...ContentFieldRules::subject($b?->subject)],
            'preview_text_b' => ['sometimes', 'nullable', 'string', 'max:255', ...ContentFieldRules::previewText($b?->preview_text)],
            'html_content_b' => ['sometimes', 'nullable', 'string', 'max:524288', ...ContentFieldRules::htmlBody($b?->html_content, templated: true)],
            'markdown_content_b' => EmailMarkdown::rules('markdown_content_b', $b?->html_content),
            'content_variables' => ['sometimes', 'nullable', 'array'],
            'content_variables.*' => ['nullable', 'string', 'max:255'],
            'filters' => ['sometimes', 'array', 'max:20'],
            ...$this->filterItemRules(),
            ...$this->projectIdRules(),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $fields = [
                'title', 'subject', 'preview_text', 'html_content', 'markdown_content', 'status', 'scheduled_at',
                'email_identity_id', 'email_template_id', 'ab_test_enabled',
                'subject_b', 'preview_text_b', 'html_content_b', 'markdown_content_b', 'content_variables', 'filters', 'project_ids',
            ];

            if (! collect($fields)->contains(fn (string $field) => $this->has($field))) {
                $validator->errors()->add('fields', 'At least one field must be provided.');
            }

            $this->validateFilterOwnership($validator);
        });
    }
}
