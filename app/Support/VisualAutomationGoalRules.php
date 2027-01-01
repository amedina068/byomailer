<?php

namespace App\Support;

use App\Enums\EnrollmentExitReason;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

/**
 * The goals and the exit conditions of a visual automation. The workflow
 * keeps them in `workflow.goals` and `workflow.exit_conditions`. Each rule
 * is a membership check: a tag, a list, a subscribed topic or a sequence.
 *
 * A contact that meets a goal leaves the automation as converted. A contact
 * that meets an exit condition leaves too. When a contact meets both, the
 * goal wins. `VisualAutomationGoalChecker` runs the check.
 */
class VisualAutomationGoalRules
{
    /**
     * The workflow keys of the two rule lists, in the order of the check.
     */
    public const KEYS = ['goals', 'exit_conditions'];

    /**
     * The exit reason of each rule list.
     *
     * @var array<string, EnrollmentExitReason>
     */
    public const REASONS = [
        'goals' => EnrollmentExitReason::Goal,
        'exit_conditions' => EnrollmentExitReason::ExitCondition,
    ];

    public const TYPES = ['has_tag', 'in_list', 'subscribed_to_topic', 'in_sequence'];

    public const MAX_RULES = 10;

    /**
     * The singular and the plural name of each rule list, for the messages.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const NAMES = [
        'goals' => ['goal', 'goals'],
        'exit_conditions' => ['exit condition', 'exit conditions'],
    ];

    /**
     * @return array<string, array<mixed>>
     */
    public static function rules(): array
    {
        $rules = [];

        foreach (self::KEYS as $key) {
            $rules["workflow.{$key}"] = ['nullable', 'array', 'list', 'max:'.self::MAX_RULES];
            $rules["workflow.{$key}.*"] = ['array:type,value'];
            $rules["workflow.{$key}.*.type"] = ['required', 'string', Rule::in(self::TYPES)];
            $rules["workflow.{$key}.*.value"] = ['required', 'integer', 'min:1'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        $messages = [];

        foreach (self::NAMES as $key => [$one, $many]) {
            $typeMessage = "Select the type of each {$one}: has tag, in list, subscribed to topic or in sequence.";
            $valueMessage = "Select a tag, list, topic or sequence for each {$one}.";

            $messages += [
                "workflow.{$key}.array" => "Send the {$many} as a list.",
                "workflow.{$key}.list" => "Send the {$many} as a list.",
                "workflow.{$key}.max" => 'An automation can have at most '.self::MAX_RULES." {$many}.",
                "workflow.{$key}.*.array" => "Each {$one} has only a type and a value.",
                "workflow.{$key}.*.type.required" => $typeMessage,
                "workflow.{$key}.*.type.string" => $typeMessage,
                "workflow.{$key}.*.type.in" => $typeMessage,
                "workflow.{$key}.*.value.required" => $valueMessage,
                "workflow.{$key}.*.value.integer" => $valueMessage,
                "workflow.{$key}.*.value.min" => $valueMessage,
            ];
        }

        return $messages;
    }

    /**
     * Each tag, list, topic and sequence of the rules must exist in the
     * account. The field rules run first, so this check reads only the rules
     * with a known type and a positive id.
     */
    public static function validate(Validator $validator, mixed $workflow, int $clientId): void
    {
        foreach (self::NAMES as $key => [, $many]) {
            $ids = [];

            foreach (self::rulesOf($workflow, $key) as $rule) {
                $record = VisualAutomationWorkflowCatalog::recordOf($rule['type']);

                if ($record !== null) {
                    $ids[$record][$rule['value']] = true;
                }
            }

            foreach ($ids as $record => $recordIds) {
                $found = VisualAutomationWorkflowValidator::MODELS[$record]::query()
                    ->where('client_id', $clientId)
                    ->whereKey(array_keys($recordIds))
                    ->count();

                if ($found !== count($recordIds)) {
                    $validator->errors()->add("workflow.{$key}", "One or more {$many} use a {$record} that is deleted or does not belong to your account.");
                }
            }
        }
    }

    /**
     * The rules of one list that have a known type and a positive id. The
     * engine and the delete guards read the rules through this method, so a
     * damaged rule never matches a contact.
     *
     * @return list<array{type: string, value: int}>
     */
    public static function rulesOf(mixed $workflow, string $key): array
    {
        $rules = data_get($workflow, $key);
        $valid = [];

        foreach (is_array($rules) ? $rules : [] as $rule) {
            $type = is_array($rule) ? ($rule['type'] ?? null) : null;
            $value = is_array($rule) ? ($rule['value'] ?? null) : null;

            if (is_string($type) && in_array($type, self::TYPES, true) && is_numeric($value) && (int) $value > 0) {
                $valid[] = ['type' => $type, 'value' => (int) $value];
            }
        }

        return $valid;
    }

    /**
     * The goals and the exit conditions together, for code that looks for
     * the records that a workflow uses.
     *
     * @return list<array{type: string, value: int}>
     */
    public static function steps(mixed $workflow): array
    {
        return [...self::rulesOf($workflow, 'goals'), ...self::rulesOf($workflow, 'exit_conditions')];
    }
}
