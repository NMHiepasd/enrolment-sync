<?php

declare(strict_types=1);

namespace App\Import;

use Generator;
use PDO;
use Throwable;

final readonly class FileStage
{
    public function __construct(private PDO $db)
    {
    }

    /**
     * @param resource $stream
     * @param PDO $db A fresh private SQLite database owned by the caller.
     */
    public static function read($stream, PDO $db): self
    {
        $db->beginTransaction();
        try {
            $db->exec(<<<'SQL'
                CREATE TABLE file_header (fields TEXT NOT NULL);
                CREATE TABLE records (
                    line INTEGER PRIMARY KEY, raw TEXT NOT NULL, normalized TEXT NOT NULL,
                    email TEXT, course TEXT, updated TEXT, reason TEXT, detail TEXT
                );
                CREATE TABLE winners (
                    email TEXT, course TEXT, first_line INTEGER, role TEXT, updated TEXT,
                    conflict INTEGER DEFAULT 0, PRIMARY KEY (email, course)
                ) WITHOUT ROWID;
                SQL);
            $insert = $db->prepare('INSERT INTO records VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            // Only the conflict flag can change after the first valid row for a key.
            $group = $db->prepare(<<<'SQL'
                INSERT INTO winners (email, course, first_line, role, updated) VALUES (?, ?, ?, ?, ?)
                ON CONFLICT (email, course) DO UPDATE SET conflict = 1 WHERE role <> excluded.role
                SQL);
            foreach (CsvRecords::read($stream) as $line => $raw) {
                $json = json_encode($raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                if ($line === 0) {
                    $validator = new RowValidator($raw);
                    $db->prepare('INSERT INTO file_header VALUES (?)')->execute([$json]);
                    continue;
                }
                [$row, $reason, $detail] = $validator->validate($raw);
                $email = $row['email'];
                $course = $row['course_code'];
                $updated = $row['source_updated_at'];
                $insert->execute([
                    $line, $json, json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    $email, $course, $updated, $reason, $detail,
                ]);
                if ($reason === null) {
                    $group->execute([$email, $course, $line, $row['role'], $updated]);
                }
            }
            $db->commit();
            return new self($db);
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    public function header(): array
    {
        $fields = $this->db->query('SELECT fields FROM file_header')->fetchColumn();
        return json_decode($fields, true, 512, JSON_THROW_ON_ERROR);
    }

    /** A null action identifies a valid winner awaiting database comparison. */
    public function rows(bool $includeRaw = true): Generator
    {
        $records = $this->db->query(<<<'SQL'
            SELECT r.line, r.raw, r.normalized, r.reason, r.detail, r.updated,
                   w.first_line, w.updated AS first_updated, w.conflict
            FROM records r LEFT JOIN winners w USING (email, course)
            ORDER BY r.line
            SQL);
        while ($record = $records->fetch(PDO::FETCH_ASSOC)) {
            $reason = $record['reason'];
            $detail = $record['detail'];
            $first = $record['first_line'];
            if ($reason === null) {
                if ($record['conflict']) {
                    $reason = 'role_conflict_in_file';
                    $detail = "Multiple roles for the email and course first seen on record $first";
                } elseif ($record['line'] !== $first) {
                    $reason = $record['updated'] < $record['first_updated'] ? 'stale_source' : 'duplicate_in_file';
                    $detail = "Compared with first valid record $first in this file";
                }
            }
            yield [
                'line' => $record['line'],
                'raw' => $includeRaw ? json_decode($record['raw'], true, 512, JSON_THROW_ON_ERROR) : null,
                'normalized' => json_decode($record['normalized'], true, 512, JSON_THROW_ON_ERROR),
                'action' => match ($reason) {
                    null => null,
                    'role_conflict_in_file' => 'conflict',
                    default => 'skip',
                },
                'reason' => $reason,
                'detail' => $detail,
            ];
        }
    }
}
