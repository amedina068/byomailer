<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The PHP constraint in composer.json is the version that self-hosted
 * instances read. It must not allow a PHP version that a locked package
 * refuses.
 */
class ComposerPhpConstraintTest extends TestCase
{
    public function test_the_root_php_constraint_is_not_lower_than_any_locked_package_needs(): void
    {
        $root = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true);
        $lock = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.lock'), true);

        $rootMinimum = $this->lowestVersion($root['require']['php']);

        $packagesThatNeedMore = [];

        foreach ([...$lock['packages'], ...$lock['packages-dev']] as $package) {
            $constraint = $package['require']['php'] ?? null;

            if ($constraint === null) {
                continue;
            }

            $packageMinimum = $this->lowestVersion($constraint);

            if (version_compare($rootMinimum, $packageMinimum, '<')) {
                $packagesThatNeedMore[] = "{$package['name']} needs PHP {$packageMinimum}";
            }
        }

        $this->assertSame([], $packagesThatNeedMore, "composer.json allows PHP {$rootMinimum}. Raise the \"php\" constraint.");
    }

    public function test_the_lock_file_platform_matches_composer_json(): void
    {
        $root = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true);
        $lock = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.lock'), true);

        $this->assertSame($root['require']['php'], $lock['platform']['php']);
    }

    /**
     * The lowest version that a constraint such as `^8.2|^8.3` or `>=8.4.1` accepts.
     */
    private function lowestVersion(string $constraint): string
    {
        $lowest = null;

        foreach (preg_split('/\s*\|\|?\s*/', trim($constraint)) as $alternative) {
            if (preg_match('/(\d+(?:\.\d+){0,2})/', $alternative, $matches) !== 1) {
                continue;
            }

            $version = $matches[1];

            if ($lowest === null || version_compare($version, $lowest, '<')) {
                $lowest = $version;
            }
        }

        return $lowest ?? '0';
    }
}
