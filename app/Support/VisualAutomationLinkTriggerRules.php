<?php

namespace App\Support;

use Illuminate\Contracts\Validation\Validator;

/**
 * The rules of the "link clicked" trigger of a visual automation. The trigger
 * keeps the link name in `data.link_name`, because `data.value` holds a record
 * id for every other node kind.
 *
 * The engine compares the normalized form of the name with the link name of
 * each click, so "Black Friday" matches the link named "black-friday".
 */
class VisualAutomationLinkTriggerRules
{
    public const KIND = 'link_clicked';

    public const FIELD = 'link_name';

    public const NAME_MESSAGE = 'Enter a link name with a letter or a digit.';

    public const OWNER_MESSAGE = 'Only the link clicked trigger can have a link name.';

    /**
     * @return array<string, array<mixed>>
     */
    public static function rules(): array
    {
        return [
            'workflow.nodes.*.data.'.self::FIELD => ['nullable', 'string', 'max:'.NamedLink::MAX_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'workflow.nodes.*.data.'.self::FIELD.'.max' => 'A link name can have at most '.NamedLink::MAX_LENGTH.' characters.',
        ];
    }

    /**
     * A link trigger needs a name with a letter or a digit. A trigger with no
     * name would start on no click, so it is an error, not "any link". Other
     * node kinds cannot have a link name.
     *
     * @param  array<int|string, array<mixed>>  $nodes
     */
    public static function validate(Validator $validator, array $nodes): void
    {
        foreach ($nodes as $index => $node) {
            $name = data_get($node, 'data.'.self::FIELD);
            $key = "workflow.nodes.{$index}.data.".self::FIELD;

            if (VisualAutomationWorkflowValidator::kindOf($node) === self::KIND) {
                if (self::normalizedName($node) === null) {
                    $validator->errors()->add($key, self::NAME_MESSAGE);
                }
            } elseif ($name !== null && $name !== '') {
                $validator->errors()->add($key, self::OWNER_MESSAGE);
            }
        }
    }

    /**
     * The link name of a trigger node in the form that the click events carry.
     *
     * @param  array<mixed>  $node
     */
    public static function normalizedName(array $node): ?string
    {
        $name = data_get($node, 'data.'.self::FIELD);

        return is_string($name) && mb_strlen($name) <= NamedLink::MAX_LENGTH ? NamedLink::normalize($name) : null;
    }
}
