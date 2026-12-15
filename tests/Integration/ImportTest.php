<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Config\DatabaseConfig;
use App\Database\ConnectionFactory;
use App\Database\SchemaManager;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;

final class ImportTest extends TestCase
{
    private PDO $db;
    private string $schema;
    private string $file;
    private const SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    protected function setUp(): void
    {
        $this->db = (new ConnectionFactory(DatabaseConfig::fromArray(getenv())))->connect();
        $this->schema = 'import_' . bin2hex(random_bytes(8));
        $this->db->exec("CREATE SCHEMA $this->schema; SET search_path TO $this->schema");
        $this->file = tempnam(sys_get_temp_dir(), 'csv');
        (new SchemaManager($this->db))->createSchema();
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        $this->db->exec("DROP SCHEMA $this->schema CASCADE");
    }

    private function startCli(array $args, array $env = []): array
    {
        $process = proc_open(
            [PHP_BINARY, 'bin/sync', 'import', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            $env + ['PGOPTIONS' => "-c search_path=$this->schema"] + getenv()
        );
        return [$process, $pipes];
    }

    private function cli(array $args, int $code = 0, array $env = []): string
    {
        return $this->finish($this->startCli($args, $env), $code);
    }

    private function finish(array $child, int $code = 0): string
    {
        [$process, $pipes] = $child;
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        self::assertSame($code, proc_close($process), $err);
        if ($code) {
            self::assertNotEmpty($err);
            self::assertSame('', $out);
        } else {
            self::assertSame('', $err);
        }
        return $out;
    }

    private function state(): array
    {
        return $this->db->query('SELECT * FROM enrolments ORDER BY email, course_code')->fetchAll();
    }

    public function testSample(): void
    {
        $expected = [];
        foreach (range(1, 36) as $line) {
            [$action, $reason] = match ($line) {
                5 => ['skip', 'invalid_email'],
                10 => ['skip', 'missing_field'],
                15, 16 => ['conflict', 'role_conflict_in_file'],
                default => ['create', 'ok'],
            };
            $expected[] = compact('line', 'action', 'reason');
        }
        $args = ['--file', self::SAMPLE, '--format=json'];
        self::assertSame(['rows' => $expected], json_decode($this->cli([...$args, '--dry-run']), true));
        self::assertSame([], $this->state());
        self::assertSame(['rows' => $expected], json_decode($this->cli($args), true));
        $saved = $this->state();
        self::assertCount(32, $saved);
        $byEmail = array_column($saved, null, 'email');
        $csv = file(self::SAMPLE, FILE_IGNORE_NEW_LINES);
        $header = explode(',', $csv[0]);
        foreach ($expected as $i => $result) {
            if ($result['action'] !== 'create') {
                continue;
            }
            $expected[$i]['action'] = 'unchanged';
            $fields = array_combine($header, explode(',', $csv[$i + 1]));
            unset($fields['notes']);
            foreach (['starts_at', 'ends_at', 'source_updated_at'] as $key) {
                $time = new DateTimeImmutable($fields[$key], new DateTimeZone('Pacific/Auckland'));
                $fields[$key] = $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s+00');
            }
            $actual = $byEmail[$fields['email']];
            foreach ($fields as $key => $value) {
                self::assertSame($value, $actual[$key]);
            }
        }
        self::assertSame(['rows' => $expected], json_decode($this->cli($args), true));
        self::assertSame($saved, $this->state());
    }

    private function apply(array $times, string $role = 'student', string $course = 'A'): string
    {
        $csv = file(self::SAMPLE)[0];
        foreach ($times as $time) {
            $csv .= "a@b.co,A,B,$course,$role,2026-01-01T00:00,2026-01-02T00:00,active,2026-01-01T13:00:00.$time,\n";
        }
        file_put_contents($this->file, $csv);
        return $this->cli(['--format=text', '--file', $this->file]);
    }

    public function testPrecedence(): void
    {
        $duplicates = "1 create ok\n2 skip duplicate_in_file\n3 skip duplicate_in_file\n";
        self::assertSame($duplicates, $this->apply([10, 20, 15]));
        self::assertSame("1 update ok\n", $this->apply([20]));
        self::assertSame("1 skip stale_source\n", $this->apply([15], 'teacher'));
        $first = $this->state()[0];
        self::assertSame('student', $first['role']);
        self::assertSame('2026-01-01 00:00:00.2+00', $first['source_updated_at']);
        self::assertSame("1 update ok\n", $this->apply([20], 'teacher'));
        self::assertSame('teacher', $this->state()[0]['role']);
        self::assertSame($first['id'], $this->state()[0]['id']);
        self::assertSame("1 create ok\n", $this->apply([15], 'student', 'B'));
        $before = $this->state();
        self::assertCount(2, $before);
        self::assertSame("1 skip stale_source\n2 skip duplicate_in_file\n", $this->apply([10, 20], 'student', 'B'));
        self::assertSame($before, $this->state());
    }

    public function testShortIncomingRowsCanReplaceWideStoredValues(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO enrolments
                (email,course_code,first_name,last_name,role,status,starts_at,ends_at,source_updated_at)
            SELECT i || '@b.co','PHY210',repeat('x', 819200),'Name','student','active',now(),now(),'2025-01-01'
            FROM generate_series(1, 165) AS i
            SQL);
        [$header, $row] = file(self::SAMPLE);
        $csv = $header;
        $expected = '';
        for ($i = 1; $i <= 165; $i++) {
            $csv .= str_replace('user1@example.com', "$i@b.co", $row);
            $expected .= "$i update ok\n";
        }
        file_put_contents($this->file, $csv);
        self::assertSame($expected, $this->cli(['--file', $this->file]));
        $updated = $this->db->query("SELECT count(*) FROM enrolments WHERE first_name='Linh'")->fetchColumn();
        self::assertSame(165, $updated);
    }

    public function testLateFailureRollsBackEarlierBatch(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE SEQUENCE reached_failure;
            CREATE FUNCTION fail_late() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.email = '501@b.co' AND (SELECT count(*) FROM enrolments) = 500 THEN
                    PERFORM nextval('reached_failure');
                    RAISE EXCEPTION 'late failure';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER late BEFORE INSERT ON enrolments FOR EACH ROW EXECUTE FUNCTION fail_late()
            SQL);
        [$header, $row] = file(self::SAMPLE);
        file_put_contents($this->file, $header);
        for ($i = 1; $i <= 501; $i++) {
            file_put_contents($this->file, str_replace('user1@example.com', "$i@b.co", $row), FILE_APPEND);
        }
        $this->cli(['--file', $this->file, '--format=json'], 1);
        // Sequences retain evidence even when all writes roll back.
        self::assertTrue($this->db->query('SELECT is_called FROM reached_failure')->fetchColumn());
        self::assertSame([], $this->state());
    }

    public function testLockTimeoutThenRetry(): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->exec("SELECT pg_advisory_xact_lock(hashtext('enrolments.import'))");
            $start = microtime(true);
            $this->cli(['--file', self::SAMPLE], 1);
            self::assertGreaterThanOrEqual(4.9, microtime(true) - $start);
            self::assertSame([], $this->state());
        } finally {
            $this->db->rollBack();
        }
        $this->cli(['--file', self::SAMPLE]);
        self::assertCount(32, $this->state());
    }

    private function waitForLock(string $name): void
    {
        $query = $this->db->prepare("SELECT EXISTS (
            SELECT FROM pg_stat_activity WHERE application_name = ? AND wait_event = 'advisory'
        )");
        $deadline = microtime(true) + 4;
        do {
            $query->execute([$name]);
            if ($query->fetchColumn()) {
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        self::fail("No advisory lock wait observed for $name");
    }

    public function testOlderImportReadsAfterNewerCommit(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE FUNCTION pause_insert() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM pg_advisory_xact_lock(42, 1);
                RETURN NEW;
            END $$;
            CREATE TRIGGER pause BEFORE INSERT ON enrolments FOR EACH ROW EXECUTE FUNCTION pause_insert()
            SQL);
        [$header, $row] = file(self::SAMPLE);
        file_put_contents($this->file, $header . str_replace('2026-02', '2026-01', $row));
        $this->db->exec('SELECT pg_advisory_lock(42, 1)');
        try {
            $new = $this->startCli(['--file', self::SAMPLE], ['PGAPPNAME' => $this->schema . 'new']);
            $this->waitForLock($this->schema . 'new');
            $old = $this->startCli(['--file', $this->file], ['PGAPPNAME' => $this->schema . 'old']);
            $this->waitForLock($this->schema . 'old');
        } finally {
            $this->db->exec('SELECT pg_advisory_unlock(42, 1)');
        }
        $this->finish($new);
        self::assertSame("1 skip stale_source\n", $this->finish($old));
        $rows = array_column($this->state(), null, 'email');
        self::assertSame('2026-02-10 19:00:00+00', $rows['user1@example.com']['source_updated_at']);
    }

    public function testBareCarriageReturnCannotHideRecords(): void
    {
        $sample = str_replace("\r\n", "\n", file_get_contents(self::SAMPLE));
        foreach ([str_replace("\n", "\r", $sample), str_replace(",\nuser2@", ",\ruser2@", $sample)] as $bad) {
            file_put_contents($this->file, $bad);
            $this->cli(['--file', $this->file], 1);
            self::assertSame([], $this->state());
        }
    }

    public function testFailedOutputReportsCommitStatus(): void
    {
        foreach ([true, false] as $dry) {
            $args = [PHP_BINARY, 'bin/sync', 'import', '--file', self::SAMPLE, '--format=json'];
            if ($dry) {
                $args[] = '--dry-run';
            }
            $process = proc_open(
                $args,
                [1 => ['file', '/dev/full', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2),
                ['PGOPTIONS' => "-c search_path=$this->schema"] + getenv()
            );
            $error = stream_get_contents($pipes[2]);
            self::assertSame(1, proc_close($process));
            self::assertStringContainsString($dry ? 'Dry run' : 'already committed', $error);
            self::assertCount($dry ? 0 : 32, $this->state());
        }
    }

    public function testErrors(): void
    {
        $args = ['--file', self::SAMPLE];
        $this->cli([], 2);
        $this->cli([...$args, '--format=xml'], 2);
        $this->cli([...$args, '--dry-run', '--dry-run'], 2);
        $this->cli(['--file', $this->file . '.missing'], 1);
        $this->cli(['--file', '/proc/self/mem'], 1);
        $this->cli(['--file', $this->file], 1);
        $this->cli($args, 1, ['DB_PORT' => '1']);
        self::assertSame([], $this->state());
    }
}
