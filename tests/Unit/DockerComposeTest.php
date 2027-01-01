<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class DockerComposeTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function composeFiles(): array
    {
        return [
            'build' => ['docker-compose.yml'],
            'image' => ['docker-compose.image.yml'],
        ];
    }

    /**
     * When the poller does not run, the SES events stay in SQS and the mails
     * stay in the status sent. Docker must start it again after each exit.
     */
    #[DataProvider('composeFiles')]
    public function test_the_ses_events_poller_always_restarts(string $file): void
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 2).'/'.$file, Yaml::PARSE_CUSTOM_TAGS);

        $service = $compose['services']['ses-events'];

        $this->assertSame('always', $service['restart']);
        $this->assertSame(['php', 'artisan', 'ses-events:poll'], $service['command']);
    }

    /**
     * Performance Schema holds more than half of the memory of an idle MySQL.
     */
    #[DataProvider('composeFiles')]
    public function test_mysql_starts_without_the_features_that_the_app_does_not_use(string $file): void
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 2).'/'.$file, Yaml::PARSE_CUSTOM_TAGS);

        $this->assertSame(
            ['mysqld', '--performance-schema=OFF', '--mysqlx=OFF'],
            $compose['services']['mysql']['command'] ?? null,
        );
    }
}
