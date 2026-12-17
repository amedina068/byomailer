<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesEmailTemplate;
use App\Models\EmailTemplate;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class UpdateEmailTemplateRequest extends FormRequest
{
    use ValidatesEmailTemplate;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->emailTemplateRules(storedHtml: EmailTemplate::query()->find($this->route('emailTemplate'))?->html_content);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $v) => $this->enforceUnsubscribeGuard($v));
    }
}
