<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Import\FileStage;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class FileStageTest extends TestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
    private const ROW = 'a@example.org,A,B,CS,student,2026-01-01T12:00,2026-07-01T12:00,active,2026-01-01T13:00';

    private PDO $db;

    protected function setUp(): void
    {
        // An empty SQLite filename creates a private temporary database on disk.
        $this->db = new PDO('sqlite:');
    }

    private function stage(string $csv): FileStage
    {
        $stream = tmpfile();
        fwrite($stream, $csv);
        rewind($stream);
        try {
            return FileStage::read($stream, $this->db);
        } finally {
            fclose($stream);
        }
    }

    public function testLogicalRecordsAndOriginalColumns(): void
    {
        $header = "\xEF\xBB\xBF\" Notes \",\" Email \"," . substr(self::HEADER, 6);
        $stage = $this->stage("$header\r\n\"one,\"\"two\"\"\r\nthree\"," . self::ROW
            . "\r\n\r\n\"end\\\"," . str_replace('CS', 'IT', self::ROW) . "\r\n");
        self::assertSame([' Notes ', ' Email ', ...explode(',', substr(self::HEADER, 6))], $stage->header());
        $rows = iterator_to_array($stage->rows());
        self::assertSame([1, 2, 3], array_column($rows, 'line'));
        self::assertSame([null, 'skip', null], array_column($rows, 'action'));
        self::assertSame([null, 'missing_field', null], array_column($rows, 'reason'));
        self::assertSame(["one,\"two\"\r\nthree", ...explode(',', self::ROW)], $rows[0]['raw']);
        self::assertSame([''], $rows[1]['raw']);
        self::assertSame("end\\", $rows[2]['raw'][0]);
    }

    public function testOneMiBExcludesRecordTerminatorButIncludesEmbeddedNewline(): void
    {
        $suffix = ",\"" . str_repeat('a', 1048576 - strlen(self::ROW) - 5) . "\r\n\"";
        $csv = self::HEADER . ",notes\r\n" . self::ROW . $suffix . "\r\n";
        self::assertNull(iterator_to_array($this->stage($csv)->rows())[0]['action']);
    }

    public function testOversizedMultilineRecordIsAFileError(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('1 MiB');
        $suffix = ",\"" . str_repeat('a', 1048576 - strlen(self::ROW) - 4) . "\r\n\"";
        $this->stage(self::HEADER . ",notes\n" . self::ROW . $suffix);
    }

    public function testReorderedColumnsKeepOriginalPositions(): void
    {
        $header = array_reverse(explode(',', self::HEADER));
        $raw = array_reverse(explode(',', self::ROW));
        $stage = $this->stage(implode(',', $header) . "\n" . implode(',', $raw));
        self::assertSame($header, $stage->header());
        $row = iterator_to_array((new FileStage($this->db))->rows())[0];
        self::assertSame($raw, $row['raw']);
        self::assertSame('a@example.org', $row['normalized']['email']);
        self::assertNull($row['action']);
    }

    public static function brokenFiles(): iterable
    {
        yield [''];
        yield [substr(self::HEADER, 6)];
        yield [self::HEADER . ', Email '];
        yield [self::HEADER . "\n" . self::ROW . "\n\"lost\n" . self::ROW];
        yield [self::HEADER . "\n" . self::ROW . "\xff"];
    }

    #[DataProvider('brokenFiles')]
    public function testFileErrorsAllowCleanRetry(string $csv): void
    {
        try {
            $this->stage($csv);
            self::fail('Expected file error');
        } catch (UnexpectedValueException $error) {
            self::assertNotEmpty($error->getMessage());
        }
        self::assertSame([], iterator_to_array($this->stage(self::HEADER)->rows()));
    }

    public function testNormalizationAndUtcPrecision(): void
    {
        $raw = [" A@Example.ORG ", "  Tra\u{0302}n\u{00a0}\tAn ", "Ma\u{0304}ori O'Brien",
            "\f cs  é-a\v", ' Assistant ', '2026-01-01T12:00', '2026-07-01T12:00:01.1',
            ' SUSPENDED ', '2024-02-29T00:00:00.123456'];
        $row = iterator_to_array($this->stage(self::HEADER . "\n" . implode(',', $raw))->rows())[0];
        self::assertSame($raw, $row['raw']);
        self::assertSame(array_combine(explode(',', self::HEADER), [
            'a@example.org', 'Trân An', "Māori O'Brien", 'CS  é-A', 'assistant',
            '2025-12-31T23:00:00.000000Z', '2026-07-01T00:00:01.100000Z', 'suspended',
            '2024-02-28T11:00:00.123456Z',
        ]), $row['normalized']);
        self::assertNull($row['action']);
    }

    public static function invalidRows(): iterable
    {
        yield [[1 => "\u{2003}", 0 => 'bad'], 'missing_field', 'first_name'];
        yield [[4 => 'Tutor', 0 => 'bad'], 'missing_field', 'role', 'Tutor'];
        yield [[7 => 'pending'], 'missing_field', 'status', 'pending'];
        yield [[0 => 'a@b@c.com', 5 => 'bad'], 'invalid_email', 'email'];
        yield [[6 => '2026-01-01T11:59:59.999999'], 'ends_before_start', 'ends_at'];
        yield [[6 => '2025-01-01T12:00', 8 => 'bad'], 'bad_date', 'source_updated_at'];
        yield [[6 => '2026-04-05T02:30'], 'bad_date', 'ends_at'];
        yield [[5 => '0001-01-01T00:00'], 'bad_date', 'starts_at'];
        $dates = [
            '2026-09-27T02:30', '2025-02-29T00:00', '2026-01-01T24:00', '2026-01-01T12:00Z',
            '2026-01-01T12:00+13:00', '2026-01-01T12:00.1', '2026-01-01T12:00:00.1234567',
        ];
        foreach ($dates as $date) {
            yield [[5 => $date], 'bad_date', 'starts_at'];
        }
    }

    #[DataProvider('invalidRows')]
    public function testValidation(array $changes, string $reason, string $field, string $value = ''): void
    {
        $raw = array_replace(explode(',', self::ROW), $changes);
        $row = iterator_to_array($this->stage(self::HEADER . "\n" . implode(',', $raw))->rows())[0];
        self::assertSame('skip', $row['action']);
        self::assertSame($reason, $row['reason']);
        self::assertStringContainsString($field, $row['detail']);
        if ($value !== '') {
            self::assertStringContainsString($value, $row['detail']);
        }
    }

    public function testLateConflictOnlyIncludesValidRecords(): void
    {
        $prefix = self::HEADER . "\n" . self::ROW . "\n" . self::ROW . "\n";
        $teacher = str_replace(['student', 'CS', 'a@'], ['teacher', ' cs ', 'A@'], self::ROW);
        $rows = iterator_to_array($this->stage($prefix . $teacher)->rows());
        self::assertSame(array_fill(0, 3, 'conflict'), array_column($rows, 'action'));
        self::assertSame(array_fill(0, 3, 'role_conflict_in_file'), array_column($rows, 'reason'));
        $this->db = new PDO('sqlite:');
        $rows = iterator_to_array($this->stage($prefix . $teacher . 'Z')->rows());
        self::assertSame([null, 'duplicate_in_file', 'bad_date'], array_column($rows, 'reason'));
    }

    public function testCompareOnlyWithFirstValidRow(): void
    {
        $csv = self::HEADER;
        foreach (['10', '20', '15', '10', '09'] as $fraction) {
            $csv .= "\n" . str_replace('2026-07', '2026-01', self::ROW) . ":00.0000$fraction";
        }
        $rows = iterator_to_array($this->stage($csv)->rows());
        self::assertSame([null, 'skip', 'skip', 'skip', 'skip'], array_column($rows, 'action'));
        self::assertSame([
            null, 'duplicate_in_file', 'duplicate_in_file', 'duplicate_in_file', 'stale_source',
        ], array_column($rows, 'reason'));
        self::assertStringContainsString('1', $rows[4]['detail']);
    }
}
