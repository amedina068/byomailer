<?php

namespace App\Http\Requests\Api;

use App\Enums\AbVariant;
use App\Enums\IdentityStatus;
use App\Http\Requests\Concerns\ValidatesNewsletterFilters;
use App\Http\Requests\Concerns\ValidatesProjectIds;
use App\Models\Message;
use App\Models\Newsletter;
use App\Rules\NotInPast;
use App\Rules\SafeHtml;
use App\Rules\SafeTemplatedHtml;
use App\Rules\ValidLiquid;
use App\Support\EmailMarkdown;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateNewsletterRequest extends FormRequest
{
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
        // Read the messages only. The controller reads the newsletter later and checks its status.
        $messages = Message::query()->whereMorphedTo('messageable', Newsletter::class)->where('messageable_id', $this->route('newsletterId'))->get();
        [$a, $b] = [$messages->first(), $messages->firstWhere('variant', AbVariant::B)];

        return [
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255', new ValidLiquid($a?->subject, showsLine: false)],
            'preview_text' => ['sometimes', 'nullable', 'string', 'max:255', new SafeHtml, new ValidLiquid($a?->preview_text, showsLine: false)],
            'html_content' => ['sometimes', 'nullable', 'string', 'max:524288', new SafeTemplatedHtml, new ValidLiquid($a?->html_content)],
            'markdown_content' => EmailMarkdown::rules('markdown_content'),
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
            'subject_b' => ['sometimes', 'nullable', 'string', 'max:255', new ValidLiquid($b?->subject, showsLine: false)],
            'preview_text_b' => ['sometimes', 'nullable', 'string', 'max:255', new SafeHtml, new ValidLiquid($b?->preview_text, showsLine: false)],
            'html_content_b' => ['sometimes', 'nullable', 'string', 'max:524288', new SafeTemplatedHtml, new ValidLiquid($b?->html_content)],
            'markdown_content_b' => EmailMarkdown::rules('markdown_content_b'),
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
