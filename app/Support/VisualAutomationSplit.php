<?php

namespace App\Support;

/**
 * The "random_split" condition of a visual automation. Each enrollment gets
 * a bucket from 0 to 99 for each split node. The bucket comes from a hash of
 * the enrollment id and the node id, not from a random number. So a step that
 * runs again takes the same branch, and two split nodes of one enrollment
 * split on their own.
 */
class VisualAutomationSplit
{
    public const MIN_PERCENT = 1;

    public const MAX_PERCENT = 99;

    public static function bucket(int $enrollmentId, string $nodeId): int
    {
        $hash = hash('sha256', $enrollmentId.':'.$nodeId);

        return (int) (hexdec(substr($hash, 0, 8)) % 100);
    }

    /**
     * Whether the enrollment takes the yes branch. A percent that is not a
     * whole number from 1 to 99 sends each contact to the no branch.
     */
    public static function takesYes(int $enrollmentId, string $nodeId, mixed $percent): bool
    {
        $percent = self::percent($percent);

        return $percent !== null && self::bucket($enrollmentId, $nodeId) < $percent;
    }

    private static function percent(mixed $percent): ?int
    {
        $value = filter_var($percent, FILTER_VALIDATE_INT);

        return is_int($value) && $value >= self::MIN_PERCENT && $value <= self::MAX_PERCENT ? $value : null;
    }
}
