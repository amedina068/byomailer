<?php

namespace Tests\Unit;

use App\Support\ContactAttributeCondition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ContactAttributeConditionTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: string, 2: string|null, 3: bool}>
     */
    public static function comparisons(): array
    {
        return [
            'equals same text' => ['pro', 'equals', 'pro', true],
            'equals ignores case' => ['Pro', 'equals', 'pRO', true],
            'equals ignores outer spaces' => [' pro ', 'equals', 'pro', true],
            'equals other text' => ['free', 'equals', 'pro', false],
            'equals numbers as numbers' => ['10', 'equals', '10.0', true],
            'equals number stored as int' => [10, 'equals', '10', true],
            'equals text that looks partly numeric' => ['10 apples', 'equals', '10', false],
            'equals a boolean' => [true, 'equals', 'true', true],
            'not_equals other text' => ['free', 'not_equals', 'pro', true],
            'not_equals same text' => ['pro', 'not_equals', 'PRO', false],
            'not_equals numbers as numbers' => ['10', 'not_equals', '10.00', false],
            'contains part' => ['Enterprise plan', 'contains', 'prise', true],
            'contains ignores case' => ['Enterprise plan', 'contains', 'PLAN', true],
            'contains no part' => ['Enterprise plan', 'contains', 'basic', false],
            'contains an empty value' => ['Enterprise plan', 'contains', '', false],
            'is_set text' => ['x', 'is_set', null, true],
            'is_set zero' => ['0', 'is_set', null, true],
            'is_set int zero' => [0, 'is_set', null, true],
            'is_set false' => [false, 'is_set', null, true],
            'is_set empty text' => ['', 'is_set', null, false],
            'is_set only spaces' => ['   ', 'is_set', null, false],
            'is_set null' => [null, 'is_set', null, false],
            'is_not_set empty text' => ['', 'is_not_set', null, true],
            'is_not_set text' => ['x', 'is_not_set', null, false],
            'greater_than numbers' => ['10', 'greater_than', '9', true],
            'greater_than is not text order' => ['10', 'greater_than', '9.5', true],
            'greater_than equal number' => ['10', 'greater_than', '10', false],
            'greater_than decimals' => ['2.5', 'greater_than', '2.25', true],
            'greater_than negative' => ['-1', 'greater_than', '-2', true],
            'greater_than text' => ['b', 'greater_than', 'a', false],
            'greater_than text value' => ['10', 'greater_than', 'abc', false],
            'greater_than text attribute' => ['abc', 'greater_than', '1', false],
            'less_than numbers' => ['9', 'less_than', '10', true],
            'less_than equal number' => ['10', 'less_than', '10', false],
            'less_than float attribute' => [1.5, 'less_than', '2', true],
            'less_than text' => ['a', 'less_than', 'b', false],
            'unknown operator' => ['pro', 'near', 'pro', false],
        ];
    }

    #[DataProvider('comparisons')]
    public function test_it_compares_the_stored_value(mixed $stored, string $operator, ?string $expected, bool $matches): void
    {
        $this->assertSame($matches, ContactAttributeCondition::matches(['plan' => $stored], 'plan', $operator, $expected));
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function missingAttribute(): array
    {
        return [
            'equals' => ['equals', false],
            'not_equals' => ['not_equals', true],
            'contains' => ['contains', false],
            'is_set' => ['is_set', false],
            'is_not_set' => ['is_not_set', true],
            'greater_than' => ['greater_than', false],
            'less_than' => ['less_than', false],
        ];
    }

    #[DataProvider('missingAttribute')]
    public function test_a_missing_attribute_gives_the_right_answer(string $operator, bool $matches): void
    {
        $this->assertSame($matches, ContactAttributeCondition::matches(['other' => 'pro'], 'plan', $operator, '5'));
        $this->assertSame($matches, ContactAttributeCondition::matches(null, 'plan', $operator, '5'));
        $this->assertSame($matches, ContactAttributeCondition::matches(['plan' => null], 'plan', $operator, '5'));
    }

    public function test_the_key_is_exact(): void
    {
        $this->assertFalse(ContactAttributeCondition::matches(['Plan' => 'pro'], 'plan', 'equals', 'pro'));
        $this->assertTrue(ContactAttributeCondition::matches(['Plan' => 'pro'], 'Plan', 'equals', 'pro'));
    }

    public function test_a_list_value_is_compared_as_json_text(): void
    {
        $this->assertTrue(ContactAttributeCondition::matches(['tags' => ['a', 'b']], 'tags', 'contains', '"a"'));
        $this->assertTrue(ContactAttributeCondition::matches(['tags' => ['a', 'b']], 'tags', 'is_set', null));
        $this->assertFalse(ContactAttributeCondition::matches(['tags' => ['a', 'b']], 'tags', 'greater_than', '1'));
    }
}
