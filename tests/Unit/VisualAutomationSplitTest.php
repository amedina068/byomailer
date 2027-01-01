<?php

namespace Tests\Unit;

use App\Support\VisualAutomationSplit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VisualAutomationSplitTest extends TestCase
{
    private const ENROLLMENTS = 20000;

    public function test_the_bucket_is_from_0_to_99_and_stable(): void
    {
        for ($id = 1; $id <= 500; $id++) {
            $bucket = VisualAutomationSplit::bucket($id, 'cond-1');

            $this->assertGreaterThanOrEqual(0, $bucket);
            $this->assertLessThanOrEqual(99, $bucket);
            $this->assertSame($bucket, VisualAutomationSplit::bucket($id, 'cond-1'));
        }
    }

    public function test_two_conditions_of_one_enrollment_split_on_their_own(): void
    {
        $same = 0;

        for ($id = 1; $id <= 1000; $id++) {
            $same += VisualAutomationSplit::bucket($id, 'cond-1') === VisualAutomationSplit::bucket($id, 'cond-2') ? 1 : 0;
        }

        $this->assertLessThan(50, $same, 'The node id must change the bucket.');
    }

    /**
     * @return array<string, array{0: int, 1: float}>
     */
    public static function percents(): array
    {
        return [
            '1 percent' => [1, 0.4],
            '10 percent' => [10, 1.0],
            '50 percent' => [50, 1.5],
            '99 percent' => [99, 0.4],
        ];
    }

    #[DataProvider('percents')]
    public function test_the_yes_share_is_near_the_percent(int $percent, float $tolerance): void
    {
        $yes = 0;

        for ($id = 1; $id <= self::ENROLLMENTS; $id++) {
            $yes += VisualAutomationSplit::takesYes($id, 'cond-1', $percent) ? 1 : 0;
        }

        $this->assertEqualsWithDelta($percent, $yes / self::ENROLLMENTS * 100, $tolerance);
    }

    public function test_1_percent_takes_only_bucket_0_and_99_percent_skips_only_bucket_99(): void
    {
        for ($id = 1; $id <= 2000; $id++) {
            $bucket = VisualAutomationSplit::bucket($id, 'cond-1');

            $this->assertSame($bucket === 0, VisualAutomationSplit::takesYes($id, 'cond-1', 1));
            $this->assertSame($bucket !== 99, VisualAutomationSplit::takesYes($id, 'cond-1', 99));
        }
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badPercents(): array
    {
        return [
            'zero' => [0],
            'hundred' => [100],
            'negative' => [-5],
            'text' => ['abc'],
            'decimal' => [50.5],
            'null' => [null],
        ];
    }

    #[DataProvider('badPercents')]
    public function test_a_bad_percent_never_takes_yes(mixed $percent): void
    {
        for ($id = 1; $id <= 200; $id++) {
            $this->assertFalse(VisualAutomationSplit::takesYes($id, 'cond-1', $percent));
        }
    }

    public function test_a_numeric_text_percent_works(): void
    {
        $this->assertSame(
            VisualAutomationSplit::takesYes(7, 'cond-1', 40),
            VisualAutomationSplit::takesYes(7, 'cond-1', '40'),
        );
    }
}
