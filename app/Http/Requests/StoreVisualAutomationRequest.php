<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesProjectIds;
use App\Support\VisualAutomationReentry;
use App\Support\VisualAutomationWorkflowValidator;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates a new or changed visual automation. A save never requires live
 * sequences: a new automation is a draft, and a live automation cannot be
 * saved (UpdateVisualAutomation). The activation checks the sequences.
 */
class StoreVisualAutomationRequest extends FormRequest
{
    use ValidatesProjectIds;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            ...VisualAutomationWorkflowValidator::rules(),
            ...VisualAutomationReentry::rules(),
            ...$this->projectIdRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...VisualAutomationWorkflowValidator::messages(),
            ...VisualAutomationReentry::messages(),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $user = $this->user();

            if ($user !== null) {
                (new VisualAutomationWorkflowValidator)->validate($validator, $this->input('workflow'), $user->client_id);
            }
        });
    }
}
