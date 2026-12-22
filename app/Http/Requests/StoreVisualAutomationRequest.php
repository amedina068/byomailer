<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesProjectIds;
use App\Support\VisualAutomationReentry;
use App\Support\VisualAutomationWorkflowValidator;
use Closure;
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

    /**
     * The workflow checks run after the field rules. On an update, the route
     * holds the id of the automation, so a step cannot start its own automation.
     * The dashboard route names it `visualAutomation`, and the API route
     * names it `visualAutomationId`.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(VisualAutomationWorkflowValidator $workflowValidator): array
    {
        return [function (Validator $validator) use ($workflowValidator): void {
            $user = $this->user();
            $automationId = $this->route('visualAutomation') ?? $this->route('visualAutomationId');

            if ($user !== null) {
                $workflowValidator->validate(
                    $validator,
                    $this->input('workflow'),
                    $user->client_id,
                    is_numeric($automationId) ? (int) $automationId : null,
                );
            }
        }];
    }
}
