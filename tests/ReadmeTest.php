<?php

declare(strict_types=1);

namespace Tkotosz\CloudEventsOutbox\Tests;

use PHPUnit\Framework\TestCase;

/** The README's usage example runs and prints what the README says it prints. */
final class ReadmeTest extends TestCase
{
    public function testTheUsageExamplePrintsWhatTheReadmeShows(): void
    {
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        if (preg_match('/## Usage\s+```php\n(.*?)```\s+```text\n(.*?)```/s', $readme, $blocks) !== 1) {
            self::fail('The README has no usage example followed by its output.');
        }

        $script = tempnam(sys_get_temp_dir(), 'readme');
        self::assertIsString($script);
        file_put_contents($script, str_replace("require 'vendor/autoload.php';", 'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';', $blocks[1]));
        try {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        } finally {
            unlink($script);
        }

        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame($blocks[2], implode("\n", $output) . "\n");
    }
}
