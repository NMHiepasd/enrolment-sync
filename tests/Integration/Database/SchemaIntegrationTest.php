<?php

declare(strict_types=1);

namespace Tests\Integration\Database;

use App\Config\DatabaseConfig;
use App\Database\ConnectionFactory;
use App\Database\SchemaManager;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SchemaIntegrationTest extends TestCase
{
    private ?PDO $pdo = null;
    private ?string $schemaName = null;

    protected function setUp(): void
    {
        $env = getenv();
        self::assertIsArray($env);

        $config = DatabaseConfig::fromArray($env);
        $this->pdo = (new ConnectionFactory($config))->connect();

        $this->schemaName = 'test_schema_' . bin2hex(random_bytes(6));
        $this->pdo->exec(sprintf('CREATE SCHEMA "%s"', $this->schemaName));
        $this->pdo->exec(sprintf('SET search_path TO "%s"', $this->schemaName));
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null && $this->schemaName !== null) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            $this->pdo->exec('SET search_path TO public');
            $this->pdo->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $this->schemaName));
        }

        $this->pdo = null;
        $this->schemaName = null;
    }

    public function testConnectionNormalizesSessionTimezoneToUtc(): void
    {
        $pdo = $this->requirePdo();
        $timezone = $pdo->query('SHOW TIME ZONE')->fetchColumn();

        self::assertSame('UTC', $timezone);
    }

    public function testCreateSchemaIsIdempotentAndPreservesExistingData(): void
    {
        $pdo = $this->requirePdo();
        $schemaManager = new SchemaManager($pdo);

        $schemaManager->createSchema();

        $columns = $this->fetchColumnTypes();
        self::assertSame(
            [
                'id' => 'bigint',
                'email' => 'text',
                'first_name' => 'text',
                'last_name' => 'text',
                'course_code' => 'text',
                'role' => 'text',
                'starts_at' => 'timestamp with time zone',
                'ends_at' => 'timestamp with time zone',
                'status' => 'text',
                'source_updated_at' => 'timestamp with time zone',
                'created_at' => 'timestamp with time zone',
                'updated_at' => 'timestamp with time zone',
            ],
            $columns,
        );

        $constraints = $this->fetchConstraintNames();
        self::assertContains('uq_enrolments_email_course', $constraints);
        self::assertContains('chk_enrolments_role', $constraints);
        self::assertContains('chk_enrolments_status', $constraints);
        self::assertContains('chk_enrolments_date_range', $constraints);

        $this->insertValidRow(
            email: 'user1@example.com',
            courseCode: 'PHY210',
            role: 'student',
            startsAt: '2026-03-11 09:00:00.123456+00',
            endsAt: '2026-11-11 17:00:00.654321+00',
            status: 'active',
            sourceUpdatedAt: '2026-02-11 08:00:00.000001+00',
        );

        // Running createSchema a second time must succeed without altering rows.
        $schemaManager->createSchema();

        $count = (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
        self::assertSame(1, $count);
    }

    public function testPreservesMicrosecondUtcInstantsAndEqualStartAndEndDates(): void
    {
        $pdo = $this->requirePdo();
        (new SchemaManager($pdo))->createSchema();

        $this->insertValidRow(
            email: 'sofia@example.com',
            firstName: "Sofia",
            lastName: "O'Brien",
            courseCode: 'ENG120',
            role: 'teacher',
            startsAt: '2026-03-24 09:00:00.123456+13',
            endsAt: '2026-03-24 09:00:00.123456+13',
            status: 'active',
            sourceUpdatedAt: '2026-02-24 08:00:00.987654+13',
        );

        $stmt = $pdo->query(
            "SELECT first_name, last_name,
                    to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS starts_utc,
                    to_char(ends_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS ends_utc,
                    to_char(source_updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS updated_utc
             FROM enrolments
             WHERE email = 'sofia@example.com' AND course_code = 'ENG120'",
        );
        self::assertNotFalse($stmt);
        $row = $stmt->fetch();
        self::assertIsArray($row);

        self::assertSame('Sofia', $row['first_name']);
        self::assertSame("O'Brien", $row['last_name']);
        self::assertSame('2026-03-23T20:00:00.123456Z', $row['starts_utc']);
        self::assertSame('2026-03-23T20:00:00.123456Z', $row['ends_utc']);
        self::assertSame('2026-02-23T19:00:00.987654Z', $row['updated_utc']);
    }

    public function testSchemaUpgradeProtectsCourseCodesAndPreservesExistingRows(): void
    {
        $pdo = $this->requirePdo();
        $manager = new SchemaManager($pdo);
        $manager->createSchema();
        $pdo->exec('ALTER TABLE enrolments DROP CONSTRAINT IF EXISTS chk_enrolments_course_code_normalized');
        $this->insertValidRow(courseCode: 'MāORI 101');

        $manager->createSchema();
        self::assertSame('MāORI 101', $pdo->query('SELECT course_code FROM enrolments')->fetchColumn());

        $this->expectException(PDOException::class);
        $this->expectExceptionCode('23514');
        $this->insertValidRow(courseCode: 'cs101');
    }

    public function testRejectsDuplicateEmailAndCourseCodeAndAllowsRoleUpdate(): void
    {
        $pdo = $this->requirePdo();
        (new SchemaManager($pdo))->createSchema();

        $this->insertValidRow(
            email: 'user15@example.com',
            courseCode: 'ENG120',
            role: 'assistant',
        );

        try {
            $this->insertValidRow(
                email: 'user15@example.com',
                courseCode: 'ENG120',
                role: 'teacher',
            );
            self::fail('Expected unique constraint violation on duplicate (email, course_code).');
        } catch (PDOException $exception) {
            self::assertSame('23505', $exception->getCode());
        }

        $update = $pdo->prepare(
            "UPDATE enrolments SET role = 'teacher' WHERE email = :email AND course_code = :course_code",
        );
        $update->execute([
            'email' => 'user15@example.com',
            'course_code' => 'ENG120',
        ]);

        $role = $pdo->query(
            "SELECT role FROM enrolments WHERE email = 'user15@example.com' AND course_code = 'ENG120'",
        )->fetchColumn();
        self::assertSame('teacher', $role);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function invalidConstraintRowProvider(): iterable
    {
        yield 'invalid role' => [['role' => 'admin']];
        yield 'invalid status' => [['status' => 'pending']];
        yield 'ends_at before starts_at' => [[
            'starts_at' => '2026-03-20 09:00:00+00',
            'ends_at' => '2026-03-19 09:00:00+00',
        ]];
        yield 'blank email' => [['email' => '   ']];
        yield 'uppercase email' => [['email' => 'User@Example.com']];
        yield 'untrimmed email' => [['email' => ' user@example.com ']];
        yield 'blank first_name' => [['first_name' => '   ']];
        yield 'blank last_name' => [['last_name' => '   ']];
        yield 'blank course_code' => [['course_code' => '   ']];
        yield 'lowercase course_code' => [['course_code' => 'cs101']];
        yield 'untrimmed course_code' => [['course_code' => ' CS101 ']];
        yield 'tab after course_code' => [['course_code' => "CS101\t"]];
    }

    /**
     * @param array<string, string> $overrides
     */
    #[DataProvider('invalidConstraintRowProvider')]
    public function testCheckConstraintsEnforceDomainInvariants(array $overrides): void
    {
        $pdo = $this->requirePdo();
        (new SchemaManager($pdo))->createSchema();

        $this->expectException(PDOException::class);
        $this->expectExceptionCode('23514');

        $this->insertValidRow(
            email: $overrides['email'] ?? 'valid@example.com',
            firstName: $overrides['first_name'] ?? 'Linh',
            lastName: $overrides['last_name'] ?? 'Nakamura',
            courseCode: $overrides['course_code'] ?? 'CS101',
            role: $overrides['role'] ?? 'student',
            startsAt: $overrides['starts_at'] ?? '2026-03-11 09:00:00+00',
            endsAt: $overrides['ends_at'] ?? '2026-11-11 17:00:00+00',
            status: $overrides['status'] ?? 'active',
            sourceUpdatedAt: $overrides['source_updated_at'] ?? '2026-02-11 08:00:00+00',
        );
    }

    public function testConfiguredConnectionSupportsExplicitSslModeAndRejectsWrongPassword(): void
    {
        $env = getenv();
        self::assertIsArray($env);

        $baseConfig = DatabaseConfig::fromArray($env);
        $explicitConfig = new DatabaseConfig(
            host: $baseConfig->host,
            port: $baseConfig->port,
            database: $baseConfig->database,
            username: $baseConfig->username,
            password: $baseConfig->password,
            sslMode: 'disable',
        );

        $explicitPdo = (new ConnectionFactory($explicitConfig))->connect();
        self::assertSame(1, (int) $explicitPdo->query('SELECT 1')->fetchColumn());

        $badConfig = new DatabaseConfig(
            host: $baseConfig->host,
            port: $baseConfig->port,
            database: $baseConfig->database,
            username: $baseConfig->username,
            password: $baseConfig->password . '-wrong',
            sslMode: 'disable',
        );

        $this->expectException(PDOException::class);
        (new ConnectionFactory($badConfig))->connect();
    }

    private function requirePdo(): PDO
    {
        self::assertInstanceOf(PDO::class, $this->pdo);

        return $this->pdo;
    }

    private function insertValidRow(
        string $email = 'user1@example.com',
        string $firstName = 'Linh',
        string $lastName = 'Nakamura',
        string $courseCode = 'PHY210',
        string $role = 'student',
        string $startsAt = '2026-03-11 09:00:00+00',
        string $endsAt = '2026-11-11 17:00:00+00',
        string $status = 'active',
        string $sourceUpdatedAt = '2026-02-11 08:00:00+00',
    ): void {
        $stmt = $this->requirePdo()->prepare(
            'INSERT INTO enrolments (
                email, first_name, last_name, course_code, role,
                starts_at, ends_at, status, source_updated_at
            ) VALUES (
                :email, :first_name, :last_name, :course_code, :role,
                :starts_at, :ends_at, :status, :source_updated_at
            )',
        );

        $stmt->execute([
            'email' => $email,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'course_code' => $courseCode,
            'role' => $role,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'status' => $status,
            'source_updated_at' => $sourceUpdatedAt,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function fetchColumnTypes(): array
    {
        $stmt = $this->requirePdo()->prepare(
            'SELECT column_name, data_type
             FROM information_schema.columns
             WHERE table_schema = :schema AND table_name = :table
             ORDER BY ordinal_position',
        );
        $stmt->execute([
            'schema' => $this->schemaName,
            'table' => 'enrolments',
        ]);

        $result = [];
        foreach ($stmt->fetchAll() as $row) {
            $result[(string) $row['column_name']] = (string) $row['data_type'];
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function fetchConstraintNames(): array
    {
        $stmt = $this->requirePdo()->prepare(
            'SELECT con.conname
             FROM pg_constraint con
             INNER JOIN pg_class rel ON rel.oid = con.conrelid
             INNER JOIN pg_namespace nsp ON nsp.oid = rel.relnamespace
             WHERE nsp.nspname = :schema AND rel.relname = :table',
        );
        $stmt->execute([
            'schema' => $this->schemaName,
            'table' => 'enrolments',
        ]);

        return array_map(static fn (array $row): string => (string) $row['conname'], $stmt->fetchAll());
    }
}
