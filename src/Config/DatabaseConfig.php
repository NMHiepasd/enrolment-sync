<?php

declare(strict_types=1);

namespace App\Config;

/**
 * Immutable PostgreSQL connection settings loaded from configuration.
 */
final readonly class DatabaseConfig
{
    public const int DEFAULT_PORT = 5432;

    /** @var list<string> */
    private const array ALLOWED_SSL_MODES = [
        'disable',
        'allow',
        'prefer',
        'require',
        'verify-ca',
        'verify-full',
    ];

    public function __construct(
        public string $host,
        public int $port,
        public string $database,
        public string $username,
        public string $password,
        public ?string $sslMode = null,
    ) {
        self::assertSafeDsnValue('DB_HOST', $this->host);
        self::assertPort($this->port);
        self::assertSafeDsnValue('DB_NAME', $this->database);

        if (trim($this->username) === '') {
            throw new ConfigurationException('Configuration key DB_USER must not be empty.');
        }

        if ($this->password === '') {
            throw new ConfigurationException('Configuration key DB_PASSWORD must not be empty.');
        }

        if ($this->sslMode !== null && !in_array($this->sslMode, self::ALLOWED_SSL_MODES, true)) {
            throw new ConfigurationException(sprintf(
                'Configuration key DB_SSLMODE has invalid value "%s". Allowed: %s.',
                $this->sslMode,
                implode(', ', self::ALLOWED_SSL_MODES),
            ));
        }
    }

    /**
     * Build a validated DatabaseConfig from an environment variable map.
     *
     * @param array<string, mixed> $env
     */
    public static function fromArray(array $env): self
    {
        $host = self::requireTrimmedString($env, 'DB_HOST');
        $port = self::parsePort($env['DB_PORT'] ?? null);
        $database = self::requireTrimmedString($env, 'DB_NAME');
        $username = self::requireTrimmedString($env, 'DB_USER');
        $password = self::requireNonEmptyPassword($env, 'DB_PASSWORD');
        $sslMode = self::parseSslMode($env['DB_SSLMODE'] ?? null);

        return new self(
            host: $host,
            port: $port,
            database: $database,
            username: $username,
            password: $password,
            sslMode: $sslMode,
        );
    }

    /**
     * Build the libpq PDO DSN string without embedding credentials.
     */
    public function toPdoDsn(): string
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $this->host,
            $this->port,
            $this->database,
        );

        if ($this->sslMode !== null) {
            $dsn .= ';sslmode=' . $this->sslMode;
        }

        return $dsn;
    }

    /**
     * @param array<string, mixed> $env
     */
    private static function requireTrimmedString(array $env, string $key): string
    {
        if (!array_key_exists($key, $env) || !is_string($env[$key])) {
            throw new ConfigurationException(sprintf('Missing required configuration key %s.', $key));
        }

        $value = trim($env[$key]);
        if ($value === '') {
            throw new ConfigurationException(sprintf('Configuration key %s must not be empty.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $env
     */
    private static function requireNonEmptyPassword(array $env, string $key): string
    {
        if (!array_key_exists($key, $env) || !is_string($env[$key])) {
            throw new ConfigurationException(sprintf('Missing required configuration key %s.', $key));
        }

        if ($env[$key] === '') {
            throw new ConfigurationException(sprintf('Configuration key %s must not be empty.', $key));
        }

        return $env[$key];
    }

    private static function parsePort(mixed $rawPort): int
    {
        if ($rawPort === null) {
            return self::DEFAULT_PORT;
        }

        if (is_int($rawPort)) {
            self::assertPort($rawPort);
            return $rawPort;
        }

        if (!is_string($rawPort)) {
            throw new ConfigurationException('Configuration key DB_PORT must be an integer between 1 and 65535.');
        }

        $trimmed = trim($rawPort);
        if ($trimmed === '') {
            return self::DEFAULT_PORT;
        }

        if (preg_match('/^\d+$/', $trimmed) !== 1) {
            throw new ConfigurationException(sprintf(
                'Configuration key DB_PORT has invalid value "%s"; expected integer between 1 and 65535.',
                $trimmed,
            ));
        }

        $port = (int) $trimmed;
        self::assertPort($port);

        return $port;
    }

    private static function parseSslMode(mixed $rawSslMode): ?string
    {
        if ($rawSslMode === null) {
            return null;
        }

        if (!is_string($rawSslMode)) {
            throw new ConfigurationException('Configuration key DB_SSLMODE must be a string.');
        }

        $normalized = strtolower(trim($rawSslMode));
        if ($normalized === '') {
            return null;
        }

        if (!in_array($normalized, self::ALLOWED_SSL_MODES, true)) {
            throw new ConfigurationException(sprintf(
                'Configuration key DB_SSLMODE has invalid value "%s". Allowed: %s.',
                $normalized,
                implode(', ', self::ALLOWED_SSL_MODES),
            ));
        }

        return $normalized;
    }

    private static function assertSafeDsnValue(string $key, string $value): void
    {
        if (trim($value) === '') {
            throw new ConfigurationException(sprintf('Configuration key %s must not be empty.', $key));
        }

        if (preg_match('/[;\x00-\x20\x27\x5c\x7f]/', $value) === 1) {
            throw new ConfigurationException(sprintf(
                'Configuration key %s cannot contain whitespace, controls, semicolons, single quotes or backslashes.',
                $key,
            ));
        }
    }

    private static function assertPort(int $port): void
    {
        if ($port < 1 || $port > 65535) {
            throw new ConfigurationException(sprintf(
                'Configuration key DB_PORT must be between 1 and 65535, got %d.',
                $port,
            ));
        }
    }
}
