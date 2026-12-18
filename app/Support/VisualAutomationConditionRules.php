<?php

namespace App\Support;

use App\Services\VisualAutomationConditionEvaluator;
use Illuminate\Contracts\Validation\Validator;

/**
 * The save rules of the data fields of the engagement, attribute and random
 * split conditions. VisualAutomationWorkflowValidator adds them to its own
 * rules, so the save and the activation check the same fields.
 * `resources/js/components/visual-automations/conditionRules.ts` copies
 * these rules for the browser check.
 */
class VisualAutomationConditionRules
{
    /**
     * The condition types whose `value` is optional. The value is a sequence
     * that limits the mails that count.
     */
    public const OPTIONAL_VALUE_TYPES = ['opened_email', 'clicked_email'];

    /** The characters of an attribute name, as in the audience filters. */
    public const ATTRIBUTE_KEY_PATTERN = '/^[\p{L}\p{N} ._-]+$/u';

    public const MAX_ATTRIBUTE_VALUE = 1000;

    /**
     * @return array<string, array<mixed>>
     */
    public static function rules(): array
    {
        $maxDays = VisualAutomationConditionEvaluator::MAX_ENGAGEMENT_DAYS;

        return [
            'workflow.nodes.*.data.days' => ['nullable', 'integer', 'min:1', "max:{$maxDays}"],
            'workflow.nodes.*.data.percent' => ['nullable', 'integer', 'min:'.VisualAutomationSplit::MIN_PERCENT, 'max:'.VisualAutomationSplit::MAX_PERCENT],
            'workflow.nodes.*.data.attribute_key' => ['nullable', 'string', 'max:255'],
            'workflow.nodes.*.data.operator' => ['nullable', 'string', 'max:50'],
            'workflow.nodes.*.data.attribute_value' => ['nullable', 'string', 'max:'.self::MAX_ATTRIBUTE_VALUE],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        $days = 'Enter a whole number of days from 1 to '.VisualAutomationConditionEvaluator::MAX_ENGAGEMENT_DAYS.'.';
        $percent = 'Enter a whole percent from '.VisualAutomationSplit::MIN_PERCENT.' to '.VisualAutomationSplit::MAX_PERCENT.'.';

        return [
            'workflow.nodes.*.data.days.integer' => $days,
            'workflow.nodes.*.data.days.min' => $days,
            'workflow.nodes.*.data.days.max' => $days,
            'workflow.nodes.*.data.percent.integer' => $percent,
            'workflow.nodes.*.data.percent.min' => $percent,
            'workflow.nodes.*.data.percent.max' => $percent,
        ];
    }

    public static function valueIsOptional(?string $kind): bool
    {
        return in_array($kind, self::OPTIONAL_VALUE_TYPES, true);
    }

    /**
     * Add an error for each required field that a condition does not have.
     * The field rules check the type and the range of each field first.
     *
     * @param  array<int|string, array<mixed>>  $nodes
     */
    public static function validate(Validator $validator, array $nodes): void
    {
        foreach ($nodes as $index => $node) {
            if (($node['type'] ?? null) !== 'condition') {
                continue;
            }

            $data = is_array($node['data'] ?? null) ? $node['data'] : [];
            $prefix = "workflow.nodes.{$index}.data";

            $errors = match (VisualAutomationWorkflowValidator::kindOf($node)) {
                'opened_email', 'clicked_email' => ($data['days'] ?? null) === null
                    ? ['days' => 'Enter the number of days to look back, from 1 to '.VisualAutomationConditionEvaluator::MAX_ENGAGEMENT_DAYS.'.']
                    : [],
                'random_split' => ($data['percent'] ?? null) === null
                    ? ['percent' => 'Enter the percent of contacts for the Yes branch, from 1 to 99.']
                    : [],
                'attribute' => self::attributeErrors($data),
                default => [],
            };

            foreach ($errors as $field => $message) {
                $validator->errors()->add("{$prefix}.{$field}", $message);
            }
        }
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, string>
     */
    private static function attributeErrors(array $data): array
    {
        $errors = [];
        $key = $data['attribute_key'] ?? null;
        $operator = $data['operator'] ?? null;
        $value = $data['attribute_value'] ?? null;

        if ($key === null || (is_string($key) && trim($key) === '')) {
            $errors['attribute_key'] = 'Enter the name of the attribute.';
        } elseif (is_string($key) && ! preg_match(self::ATTRIBUTE_KEY_PATTERN, $key)) {
            $errors['attribute_key'] = 'An attribute name can have only letters, numbers, spaces, dots, dashes and underscores.';
        }

        if (! in_array($operator, ContactAttributeCondition::OPERATORS, true)) {
            $errors['operator'] = 'Select how to compare the attribute.';

            return $errors;
        }

        if (in_array($operator, ContactAttributeCondition::VALUELESS_OPERATORS, true) || ! is_scalar($value ?? '')) {
            return $errors;
        }

        $text = trim((string) $value);

        if ($text === '') {
            $errors['attribute_value'] = 'Enter a value to compare with.';
        } elseif (in_array($operator, ContactAttributeCondition::NUMERIC_OPERATORS, true) && ! is_numeric($text)) {
            $errors['attribute_value'] = 'Enter a number to compare with.';
        }

        return $errors;
    }
}
