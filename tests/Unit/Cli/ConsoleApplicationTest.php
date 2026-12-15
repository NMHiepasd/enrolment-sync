<?php

declare(strict_types=1);

namespace Tests\Unit\Cli;

use App\Cli\ConsoleApplication;
use PHPUnit\Framework\TestCase;

final class ConsoleApplicationTest extends TestCase
{
    public function testHelpFlagPrintsUsageToStdoutAndExitsZero(): void
    {
        $stdout = $this->openMemoryStream();
        $stderr = $this->openMemoryStream();

        $exitCode = (new ConsoleApplication())->run(['bin/sync', '--help'], [], $stdout, $stderr);

        self::assertSame(ConsoleApplication::EXIT_SUCCESS, $exitCode);
        self::assertStringContainsString('php bin/sync create-schema', $this->readStream($stdout));
        self::assertSame('', $this->readStream($stderr));
    }

    public function testMissingCommandWritesErrorToStderrAndExitsUsage(): void
    {
        $stdout = $this->openMemoryStream();
        $stderr = $this->openMemoryStream();

        $exitCode = (new ConsoleApplication())->run(['bin/sync'], [], $stdout, $stderr);

        self::assertSame(ConsoleApplication::EXIT_USAGE, $exitCode);
        self::assertSame('', $this->readStream($stdout));
        self::assertStringContainsString('missing command', $this->readStream($stderr));
    }

    public function testUnknownCommandWritesErrorToStderrAndExitsUsage(): void
    {
        $stdout = $this->openMemoryStream();
        $stderr = $this->openMemoryStream();

        $exitCode = (new ConsoleApplication())->run(['bin/sync', 'unknown'], [], $stdout, $stderr);

        self::assertSame(ConsoleApplication::EXIT_USAGE, $exitCode);
        self::assertSame('', $this->readStream($stdout));
        self::assertStringContainsString('unknown command "unknown"', $this->readStream($stderr));
    }

    public function testCreateSchemaRejectsExtraArguments(): void
    {
        $stdout = $this->openMemoryStream();
        $stderr = $this->openMemoryStream();

        $exitCode = (new ConsoleApplication())->run(
            ['bin/sync', 'create-schema', '--unexpected'],
            [],
            $stdout,
            $stderr,
        );

        self::assertSame(ConsoleApplication::EXIT_USAGE, $exitCode);
        self::assertSame('', $this->readStream($stdout));
        self::assertStringContainsString('--unexpected', $this->readStream($stderr));
    }

    public function testCreateSchemaFailsWithConfigurationErrorWhenEnvMissing(): void
    {
        $stdout = $this->openMemoryStream();
        $stderr = $this->openMemoryStream();

        $exitCode = (new ConsoleApplication())->run(
            ['bin/sync', 'create-schema'],
            ['DB_HOST' => 'db', 'DB_NAME' => 'sync', 'DB_USER' => 'sync'],
            $stdout,
            $stderr,
        );

        self::assertSame(ConsoleApplication::EXIT_ERROR, $exitCode);
        self::assertSame('', $this->readStream($stdout));
        self::assertStringContainsString('Configuration error:', $this->readStream($stderr));
        self::assertStringContainsString('DB_PASSWORD', $this->readStream($stderr));
    }

    public function testCreateSchemaFailsGracefullyWhenDatabaseConnectionFails(): void
    {
        $stdout = $this->openMemoryStream();
        $stderr = $this->openMemoryStream();
        $secret = 'super-secret-password-9876';

        $exitCode = (new ConsoleApplication())->run(
            ['bin/sync', 'create-schema'],
            [
                'DB_HOST' => '127.0.0.1',
                'DB_PORT' => '1',
                'DB_NAME' => 'sync',
                'DB_USER' => 'sync',
                'DB_PASSWORD' => $secret,
            ],
            $stdout,
            $stderr,
        );

        $stderrText = $this->readStream($stderr);
        self::assertSame(ConsoleApplication::EXIT_ERROR, $exitCode);
        self::assertSame('', $this->readStream($stdout));
        self::assertStringContainsString('Database error:', $stderrText);
        self::assertStringNotContainsString($secret, $stderrText);
    }

    /**
     * @return resource
     */
    private function openMemoryStream(): mixed
    {
        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);

        return $stream;
    }

    /**
     * @param resource $stream
     */
    private function readStream(mixed $stream): string
    {
        rewind($stream);
        $content = stream_get_contents($stream);
        self::assertIsString($content);

        return $content;
    }
}
