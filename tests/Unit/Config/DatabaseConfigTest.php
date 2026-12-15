<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\ConfigurationException;
use App\Config\DatabaseConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseConfigTest extends TestCase
{
    public function testLoadsValidConfigurationWithAllSettings(): void
    {
        $config = DatabaseConfig::fromArray([
            'DB_HOST' => ' postgres-host ',
            'DB_PORT' => ' 5433 ',
            'DB_NAME' => ' enrolment_db ',
            'DB_USER' => ' enrolment_user ',
            'DB_PASSWORD' => ' secret with spaces ',
            'DB_SSLMODE' => ' Require ',
        ]);

        self::assertSame('postgres-host', $config->host);
        self::assertSame(5433, $config->port);
        self::assertSame('enrolment_db', $config->database);
        self::assertSame('enrolment_user', $config->username);
        self::assertSame(' secret with spaces ', $config->password);
        self::assertSame('require', $config->sslMode);
        self::assertSame(
            'pgsql:host=postgres-host;port=5433;dbname=enrolment_db;sslmode=require',
            $config->toPdoDsn(),
        );
    }

    public function testDefaultsPortTo5432WhenOmittedOrEmpty(): void
    {
        $base = [
            'DB_HOST' => 'db',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
        ];

        $configOmitted = DatabaseConfig::fromArray($base);
        self::assertSame(5432, $configOmitted->port);
        self::assertNull($configOmitted->sslMode);
        self::assertSame('pgsql:host=db;port=5432;dbname=sync', $configOmitted->toPdoDsn());

        $configEmpty = DatabaseConfig::fromArray($base + ['DB_PORT' => '   ', 'DB_SSLMODE' => '']);
        self::assertSame(5432, $configEmpty->port);
        self::assertNull($configEmpty->sslMode);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function missingOrBlankRequiredKeysProvider(): iterable
    {
        $valid = [
            'DB_HOST' => 'db',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
        ];

        foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) {
            $missing = $valid;
            unset($missing[$key]);
            yield 'missing ' . $key => [$missing, $key];

            $empty = $valid;
            $empty[$key] = '';
            yield 'empty ' . $key => [$empty, $key];
        }

        $whitespaceHost = $valid;
        $whitespaceHost['DB_HOST'] = " \t\n ";
        yield 'whitespace DB_HOST' => [$whitespaceHost, 'DB_HOST'];
    }

    /**
     * @param array<string, mixed> $env
     */
    #[DataProvider('missingOrBlankRequiredKeysProvider')]
    public function testRejectsMissingOrBlankRequiredKeys(array $env, string $expectedKey): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($expectedKey);

        DatabaseConfig::fromArray($env);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidPortProvider(): iterable
    {
        yield 'zero' => ['0'];
        yield 'above max' => ['65536'];
        yield 'negative' => ['-1'];
        yield 'alphabetic' => ['abc'];
        yield 'float' => ['5432.5'];
        yield 'array' => [['5432']];
    }

    #[DataProvider('invalidPortProvider')]
    public function testRejectsInvalidPort(mixed $port): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('DB_PORT');

        DatabaseConfig::fromArray([
            'DB_HOST' => 'db',
            'DB_PORT' => $port,
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
        ]);
    }

    public function testRejectsInvalidSslMode(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('DB_SSLMODE');

        DatabaseConfig::fromArray([
            'DB_HOST' => 'db',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
            'DB_SSLMODE' => 'bogus',
        ]);
    }

    public function testRejectsDatabaseNamesWithEmbeddedSpaces(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('DB_NAME');

        new DatabaseConfig('db', 5432, 'sync review', 'sync', 'secret');
    }

    public function testRejectsUnsafeDsnCharacters(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('DB_HOST');

        DatabaseConfig::fromArray([
            'DB_HOST' => 'db;dbname=other',
            'DB_NAME' => 'sync',
            'DB_USER' => 'sync',
            'DB_PASSWORD' => 'sync',
        ]);
    }
}
