<?php

namespace App\Http\Requests\Api;

use App\Http\Requests\StoreVisualAutomationRequest;

/**
 * Validates a partial change of a visual automation through the API. Each
 * top-level field of the save request is optional. A sent workflow gets all
 * the rules of a save, and it replaces the stored workflow.
 */
class UpdateVisualAutomationRequest extends StoreVisualAutomationRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [];

        foreach (parent::rules() as $key => $keyRules) {
            $keyRules = (array) $keyRules;

            if (! str_contains($key, '.') && $key !== 'project_ids') {
                $keyRules = ['sometimes', ...array_filter($keyRules, fn ($rule): bool => $rule !== 'required')];
            } elseif (str_starts_with($key, 'workflow.')) {
                $keyRules = ['exclude_without:workflow', ...$keyRules];
            }

            $rules[$key] = array_values($keyRules);
        }

        return $rules;
    }
}
