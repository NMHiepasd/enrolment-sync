<?php

declare(strict_types=1);

namespace App\Cli;

use App\Config\ConfigurationException;
use App\Config\DatabaseConfig;
use App\Database\ConnectionFactory;
use App\Database\SchemaManager;
use Throwable;

/**
 * CLI command dispatcher for Enrolment Sync.
 */
final readonly class ConsoleApplication
{
    public const int EXIT_SUCCESS = 0;
    public const int EXIT_ERROR = 1;
    public const int EXIT_USAGE = 2;

    /**
     * Execute the CLI command and return a process exit code.
     *
     * @param list<string> $argv
     * @param array<string, mixed> $env
     * @param resource $stdout
     * @param resource $stderr
     */
    public function run(array $argv, array $env, mixed $stdout, mixed $stderr): int
    {
        $args = array_slice($argv, 1);

        if ($args === []) {
            $this->writeLine($stderr, 'Error: missing command.');
            $this->writeUsage($stderr);
            return self::EXIT_USAGE;
        }

        $command = $args[0];

        if ($command === '--help' || $command === '-h' || $command === 'help') {
            $this->writeUsage($stdout);
            return self::EXIT_SUCCESS;
        }

        return match ($command) {
            'import' => (new ImportCommand())->run(array_slice($args, 1), $env, $stdout, $stderr),
            'create-schema' => $this->handleCreateSchema(array_slice($args, 1), $env, $stdout, $stderr),
            default => $this->handleUnknownCommand($command, $stderr),
        };
    }

    /**
     * @param list<string> $args
     * @param array<string, mixed> $env
     * @param resource $stdout
     * @param resource $stderr
     */
    private function handleCreateSchema(array $args, array $env, mixed $stdout, mixed $stderr): int
    {
        if ($args === ['--help'] || $args === ['-h']) {
            $this->writeLine($stdout, 'Usage: php bin/sync create-schema');
            return self::EXIT_SUCCESS;
        }

        if ($args !== []) {
            $this->writeLine($stderr, sprintf(
                'Error: create-schema does not accept unexpected argument(s): %s',
                implode(' ', $args),
            ));
            return self::EXIT_USAGE;
        }

        try {
            $config = DatabaseConfig::fromArray($env);
            $pdo = (new ConnectionFactory($config))->connect();
            (new SchemaManager($pdo))->createSchema();
        } catch (ConfigurationException $exception) {
            $this->writeLine($stderr, 'Configuration error: ' . $exception->getMessage());
            return self::EXIT_ERROR;
        } catch (Throwable $exception) {
            $this->writeLine($stderr, 'Database error: ' . $exception->getMessage());
            return self::EXIT_ERROR;
        }

        $this->writeLine($stdout, 'Database schema is ready.');

        return self::EXIT_SUCCESS;
    }

    /**
     * @param resource $stderr
     */
    private function handleUnknownCommand(string $command, mixed $stderr): int
    {
        $this->writeLine($stderr, sprintf('Error: unknown command "%s".', $command));
        $this->writeUsage($stderr);

        return self::EXIT_USAGE;
    }

    /**
     * @param resource $stream
     */
    private function writeUsage(mixed $stream): void
    {
        $this->writeLine($stream, 'Usage:');
        $this->writeLine($stream, '  php bin/sync create-schema');
        $this->writeLine($stream, '  ' . ImportCommand::USAGE);
        $this->writeLine($stream, '  php bin/sync --help');
    }

    /**
     * @param resource $stream
     */
    private function writeLine(mixed $stream, string $line): void
    {
        fwrite($stream, $line . PHP_EOL);
    }
}
