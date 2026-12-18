<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesClientTemplate;
use App\Rules\SafeHtml;
use App\Support\ContentSlot;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The email of a send_email node from the builder. A draft can have no
 * subject, no body and no sender. The activation checks them.
 */
class SaveVisualAutomationEmailRequest extends FormRequest
{
    use ValidatesClientTemplate;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'subject' => ['nullable', 'string', 'max:255'],
            'preview_text' => ['nullable', 'string', 'max:255', new SafeHtml],
            'content' => ['nullable', 'string', 'max:524288', new SafeHtml],
            'email_template_id' => ['nullable', 'integer', $this->clientTemplateExistsRule()],
            'email_identity_id' => [
                'nullable',
                'integer',
                Rule::exists('email_identities', 'id')->where(fn ($query) => $query->where('client_id', $this->user()?->client_id ?? 0)),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('email_template_id') !== null && ! ContentSlot::hasWrapper((string) $this->input('content', ''))) {
                $validator->errors()->add('content', 'Message must keep the template content slot. Re-apply the template or edit inside the slot.');
            }
        });
    }

    /**
     * The changes for SaveVisualAutomationEmail.
     *
     * @return array{subject: ?string, preview_text: ?string, email_identity_id: ?int, html_content: string, email_template_id: ?int}
     */
    public function changes(): array
    {
        $data = $this->validated();

        return [
            'subject' => $data['subject'] ?? null,
            'preview_text' => $data['preview_text'] ?? null,
            'email_identity_id' => isset($data['email_identity_id']) ? (int) $data['email_identity_id'] : null,
            'html_content' => $data['content'] ?? '',
            'email_template_id' => isset($data['email_template_id']) ? (int) $data['email_template_id'] : null,
        ];
    }
}
