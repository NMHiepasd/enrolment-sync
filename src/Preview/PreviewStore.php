<?php

declare(strict_types=1);

namespace App\Preview;

use App\Import\FileStage;
use App\Import\Importer;
use PDO;
use RuntimeException;
use Throwable;

final readonly class PreviewStore
{
    private const ID = '/^\d{10}-[a-f0-9]{32}$/D';
    private const TTL = 1800;

    public function __construct(private string $dir)
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Preview storage unavailable');
        }
        foreach (glob("$dir/*.sqlite") as $path) {
            $id = basename($path, '.sqlite');
            if (preg_match(self::ID, $id) && (int) $id <= time()) {
                @unlink($path);
            }
        }
    }

    public function open(string $id): Preview
    {
        if (!preg_match(self::ID, $id)) {
            throw new RuntimeException('Unknown preview', 404);
        }
        if ((int) $id <= time()) {
            throw new RuntimeException('Preview expired', 410);
        }
        $path = "$this->dir/$id.sqlite";
        if (!is_file($path)) {
            throw new RuntimeException('Unknown preview', 404);
        }
        $db = new PDO("sqlite:$path", options: [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
        return new Preview($id, $db);
    }

    /** @param resource $stream */
    public function create($stream, Importer $importer): Preview
    {
        $token = bin2hex(random_bytes(16));
        $path = "$this->dir/$token.pending";
        try {
            $this->build(new PDO("sqlite:$path"), $stream, $importer);
            $id = (time() + self::TTL) . '-' . $token;
            if (!rename($path, "$this->dir/$id.sqlite")) {
                throw new RuntimeException('Cannot publish preview');
            }
            return $this->open($id);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function build(PDO $db, $stream, Importer $importer): void
    {
        $stage = FileStage::read($stream, $db);
        $db->beginTransaction();
        try {
            $db->exec('CREATE TABLE decisions (
                line INTEGER PRIMARY KEY, action TEXT, reason TEXT, detail TEXT, snapshot TEXT
            )');
            $insert = $db->prepare('INSERT INTO decisions VALUES (?, ?, ?, ?, ?)');
            $importer->run($stage, true, static function (array $row) use ($insert): void {
                $insert->execute([
                    $row['line'], $row['action'], $row['reason'], $row['detail'], $row['before'] ?? null,
                ]);
            });
            $db->exec('CREATE INDEX by_action ON decisions(action, line);
                CREATE INDEX by_reason ON decisions(reason, line)');
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }
}
