<?php

declare(strict_types=1);

namespace App\Preview;

use App\Import\FileStage;
use App\Import\Importer;
use Generator;
use PDO;
use RuntimeException;

final readonly class Preview
{
    private const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'];
    private const REASONS = [
        'ok', 'missing_field', 'invalid_email', 'bad_date', 'ends_before_start',
        'stale_source', 'duplicate_in_file', 'role_conflict_in_file',
    ];

    public function __construct(private string $id, private PDO $db)
    {
    }

    public function copyStage(string $destination): void
    {
        // Copy from the open SQLite handle, even if expiry unlinks the original during refresh.
        $this->db->prepare('VACUUM INTO ?')->execute([$destination]);
    }

    public function apply(Importer $importer): array
    {
        $summary = $this->summary();
        $expected = $this->db->query('SELECT line, action, reason, snapshot FROM decisions ORDER BY line');
        // Importer invokes this callback under its write lock, before writing each batch.
        // A mismatch throws inside the transaction, rolling back earlier batches too.
        $importer->run(new FileStage($this->db), false, static function (array $row) use ($expected): void {
            $current = [$row['line'], $row['action'], $row['reason'], $row['before'] ?? null];
            if ($expected->fetch(PDO::FETCH_NUM) !== $current) {
                throw new RuntimeException('Stored enrolments changed. Refresh and review before applying.', 409);
            }
        });
        return $summary;
    }

    public function summary(): array
    {
        $counts = array_fill_keys(self::ACTIONS, 0);
        foreach ($this->db->query('SELECT action, count(*) FROM decisions GROUP BY action') as [$action, $n]) {
            $counts[$action] = $n;
        }
        return [
            'preview_id' => $this->id,
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $this->id),
            'total' => array_sum($counts),
            'summary' => $counts,
        ];
    }

    public function page(array $query): array
    {
        $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT);
        $size = filter_var($query['page_size'] ?? 50, FILTER_VALIDATE_INT);
        if ($page < 1 || $page > intdiv(PHP_INT_MAX, 100) || $size < 1 || $size > 100) {
            throw new RuntimeException('Expected a positive page and page_size between 1 and 100', 400);
        }
        $filters = [];
        $values = [];
        foreach (['action' => self::ACTIONS, 'reason' => self::REASONS] as $field => $allowed) {
            if (isset($query[$field])) {
                if (!in_array($query[$field], $allowed, true)) {
                    throw new RuntimeException("Unknown $field filter", 400);
                }
                $filters[] = "$field = ?";
                $values[] = $query[$field];
            }
        }
        $where = $filters ? ' WHERE ' . implode(' AND ', $filters) : '';
        $count = $this->db->prepare("SELECT count(*) FROM decisions$where");
        $count->execute($values);
        $offset = ($page - 1) * $size;
        $rows = $this->db->prepare("SELECT d.line, d.action, d.reason, d.detail, d.snapshot, r.normalized, r.raw
            FROM (SELECT * FROM decisions$where ORDER BY line LIMIT $size OFFSET $offset) d
            JOIN records r USING (line) ORDER BY d.line");
        $rows->execute($values);
        return $this->summary() + [
            'matched' => $count->fetchColumn(), 'page' => $page, 'page_size' => $size,
            'header' => (new FileStage($this->db))->header(),
            'rows' => (static function () use ($rows): Generator {
                while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                    $row['before'] = json_decode($row['snapshot'] ?? 'null', true, 512, JSON_THROW_ON_ERROR);
                    unset($row['snapshot']);
                    foreach (['normalized', 'raw'] as $key) {
                        $row[$key] = json_decode($row[$key], true, 512, JSON_THROW_ON_ERROR);
                    }
                    yield $row;
                }
            })(),
        ];
    }

    public function rejects(): Generator
    {
        $header = (new FileStage($this->db))->header();
        $width = max(count($header), (int) $this->db->query(
            "SELECT max(json_array_length(r.raw)) FROM decisions d JOIN records r USING (line)
             WHERE d.action IN ('skip','conflict')"
        )->fetchColumn());
        $used = array_map(static fn(string $name) => strtolower(trim($name)), $header);
        $append = static function (string $name) use (&$header, &$used): void {
            while (in_array($name, $used, true)) {
                $name = 'sync_' . $name;
            }
            $used[] = $header[] = $name;
        };
        while (count($header) < $width) {
            $append('extra_' . (count($header) + 1));
        }
        foreach (['line', 'action', 'reason', 'detail'] as $name) {
            $append($name);
        }
        yield $header;
        $rows = $this->db->query("SELECT r.raw, d.line, d.action, d.reason, d.detail
            FROM decisions d JOIN records r USING (line) WHERE d.action IN ('skip','conflict') ORDER BY d.line");
        while ($row = $rows->fetch(PDO::FETCH_NUM)) {
            $raw = json_decode(array_shift($row), true, 512, JSON_THROW_ON_ERROR);
            yield [...array_pad($raw, $width, ''), ...$row];
        }
    }
}
