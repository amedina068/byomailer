<?php

namespace App\Support;

use Illuminate\Validation\Rules\In;
use Illuminate\Validation\ValidationRuleParser;
use Stringable;

/**
 * Reads the node types, the node kinds and the data fields of a visual
 * automation workflow from the save rules of `VisualAutomationWorkflowValidator`.
 * The MCP tools then show each new node type or kind as soon as the
 * validator accepts it.
 */
class VisualAutomationWorkflowCatalog
{
    private const NODE_TYPE_RULE = 'workflow.nodes.*.type';

    private const DATA_FIELD_PREFIX = 'workflow.nodes.*.data.';

    /**
     * The node types that a workflow accepts, for example "trigger" and "delay".
     *
     * @return list<string>
     */
    public static function nodeTypes(): array
    {
        return self::allowedValues(VisualAutomationWorkflowValidator::rules()[self::NODE_TYPE_RULE] ?? []) ?? [];
    }

    /**
     * The data key that holds the kind of a node type, or null when the node
     * type has no kind (a delay).
     */
    public static function kindKey(string $nodeType): ?string
    {
        return VisualAutomationWorkflowValidator::TYPE_KEYS[$nodeType] ?? null;
    }

    /**
     * The kinds of a node type, for example the trigger types of "trigger".
     *
     * @return list<string>
     */
    public static function kinds(string $nodeType): array
    {
        $key = self::kindKey($nodeType);

        if ($key === null) {
            return [];
        }

        return self::dataFields()[$key]['allowed_values'] ?? [];
    }

    /**
     * The record that the value of a node kind points to, for example "tag",
     * or null when the value is not a record id.
     */
    public static function recordOf(?string $kind): ?string
    {
        foreach (VisualAutomationWorkflowValidator::REFERENCES as $record => $kinds) {
            if (in_array($kind, $kinds, true)) {
                return $record;
            }
        }

        return null;
    }

    /**
     * The types of a goal or an exit condition, for example "has_tag".
     *
     * @return list<string>
     */
    public static function ruleTypes(): array
    {
        return self::allowedValues(VisualAutomationWorkflowValidator::rules()['workflow.goals.*.type'] ?? []) ?? [];
    }

    /**
     * Each key of the node `data` object, with its save rules and the values
     * that it accepts when the rules limit them.
     *
     * @return array<string, array{rules: list<string>, allowed_values: list<string>|null}>
     */
    public static function dataFields(): array
    {
        $fields = [];

        foreach (VisualAutomationWorkflowValidator::rules() as $key => $rules) {
            if (! str_starts_with($key, self::DATA_FIELD_PREFIX)) {
                continue;
            }

            $fields[substr($key, strlen(self::DATA_FIELD_PREFIX))] = [
                'rules' => self::ruleNames($rules),
                'allowed_values' => self::allowedValues($rules),
            ];
        }

        return $fields;
    }

    /**
     * @param  array<mixed>|string  $rules
     * @return list<string>|null
     */
    private static function allowedValues(array|string $rules): ?array
    {
        foreach ((array) $rules as $rule) {
            if ($rule instanceof In) {
                [, $values] = ValidationRuleParser::parse((string) $rule);

                return array_values(array_map(strval(...), $values));
            }
        }

        return null;
    }

    /**
     * The rules as text, without the "in" rule. `allowed_values` shows it.
     *
     * @param  array<mixed>|string  $rules
     * @return list<string>
     */
    private static function ruleNames(array|string $rules): array
    {
        $names = [];

        foreach ((array) $rules as $rule) {
            if (is_string($rule)) {
                $names[] = $rule;
            } elseif ($rule instanceof Stringable && ! $rule instanceof In) {
                $names[] = (string) $rule;
            }
        }

        return $names;
    }
}
