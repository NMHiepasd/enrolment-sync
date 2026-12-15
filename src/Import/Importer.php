<?php

declare(strict_types=1);

namespace App\Import;

use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

final readonly class Importer
{
    private const INPUT = <<<'SQL'
        jsonb_to_recordset(CAST(? AS jsonb)) AS i(
            line integer, email text, course_code text, first_name text, last_name text,
            role text, status text, starts_at timestamptz, ends_at timestamptz, source_updated_at timestamptz
        )
        SQL;

    public function __construct(private PDO $db)
    {
    }

    /** The sink must keep results private until this method returns successfully. */
    public function run(FileStage $stage, bool $dryRun, callable $sink): void
    {
        $this->db->beginTransaction();
        try {
            if ($dryRun) {
                $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } else {
                $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $this->db->exec("SET LOCAL lock_timeout = '5s'");
                $this->db->exec("SELECT pg_advisory_xact_lock(hashtext('enrolments.import'))");
            }
            $batch = [];
            // Wide fields can exhaust memory well before 500 rows. Raw CSV stays on disk.
            $bytes = 0;
            foreach ($stage->rows(includeRaw: false) as $row) {
                $bytes += array_sum(array_map('strlen', $row['normalized'])) + strlen($row['detail'] ?? '');
                $batch[] = $row;
                if (count($batch) === 500 || $bytes >= 1024 * 1024) {
                    $this->process($batch, $dryRun, $sink);
                    $batch = [];
                    $bytes = 0;
                }
            }
            $this->process($batch, $dryRun, $sink);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    private function process(array $batch, bool $dryRun, callable $sink): void
    {
        $candidates = [];
        foreach ($batch as $row) {
            if ($row['action'] === null) {
                $candidates[] = ['line' => $row['line']] + $row['normalized'];
            }
        }
        $decisions = $candidates ? $this->compare($candidates) : null;
        $writes = [];
        foreach ($batch as $row) {
            if ($row['action'] === null) {
                // Old values may dwarf the incoming file. Keep only one snapshot in PHP.
                $decision = $decisions->fetch(PDO::FETCH_ASSOC);
                if (!$decision || $decision['line'] !== $row['line']) {
                    throw new RuntimeException('Unexpected database comparison order');
                }
                $row['action'] = $decision['action'];
                $row['before'] = $decision['snapshot'];
                $row['reason'] = 'ok';
                if ($row['action'] === 'skip') {
                    $row['reason'] = 'stale_source';
                    $row['detail'] = 'Older than the stored enrolment';
                } elseif (!$dryRun && $row['action'] !== 'unchanged') {
                    $writes[] = $row['normalized'];
                }
            }
            $sink($row);
        }
        if ($writes) {
            $this->write($writes);
        }
    }

    private function compare(array $rows): PDOStatement
    {
        $input = self::INPUT;
        $query = $this->db->prepare(<<<SQL
            SELECT i.line, CASE
                WHEN e.id IS NULL THEN 'create'
                WHEN i.source_updated_at < e.source_updated_at THEN 'skip'
                WHEN (i.source_updated_at, i.first_name, i.last_name, i.role, i.status, i.starts_at, i.ends_at)
                   = (e.source_updated_at, e.first_name, e.last_name, e.role, e.status, e.starts_at, e.ends_at)
                    THEN 'unchanged'
                ELSE 'update'
            END AS action,
            CASE WHEN e.id IS NOT NULL THEN
                to_jsonb(e) - 'id' - 'created_at' - 'updated_at'
            END AS snapshot
            FROM $input LEFT JOIN enrolments e USING (email, course_code)
            ORDER BY i.line
            SQL);
        $query->execute([json_encode($rows, JSON_THROW_ON_ERROR)]);
        return $query;
    }

    private function write(array $rows): void
    {
        $input = self::INPUT;
        $query = $this->db->prepare(<<<SQL
            INSERT INTO enrolments
                (email, course_code, first_name, last_name, role, status, starts_at, ends_at, source_updated_at)
            SELECT email, course_code, first_name, last_name, role, status, starts_at, ends_at, source_updated_at
            FROM $input
            ON CONFLICT (email, course_code) DO UPDATE SET
                first_name = excluded.first_name, last_name = excluded.last_name,
                role = excluded.role, status = excluded.status,
                starts_at = excluded.starts_at, ends_at = excluded.ends_at,
                source_updated_at = excluded.source_updated_at, updated_at = CURRENT_TIMESTAMP
            SQL);
        $query->execute([json_encode($rows, JSON_THROW_ON_ERROR)]);
    }
}
