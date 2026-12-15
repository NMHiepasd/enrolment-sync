<?php

declare(strict_types=1);

namespace App\Cli;

use App\Config\ConfigurationException;
use App\Config\DatabaseConfig;
use App\Database\ConnectionFactory;
use App\Import\FileStage;
use App\Import\Importer;
use PDO;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

final class ImportCommand
{
    public const USAGE = 'php bin/sync import --file <csv> [--dry-run] [--format=json|text]';

    public function run(array $args, array $env, $out, $err): int
    {
        if ($args === ['--help'] || $args === ['-h']) {
            fwrite($out, self::USAGE . PHP_EOL);
            return 0;
        }
        $file = $format = null;
        $dry = false;
        while ($args) {
            $arg = array_shift($args);
            if ($arg === '--file' && $file === null && $args && !str_starts_with($args[0], '--')) {
                $file = array_shift($args);
            } elseif ($arg === '--dry-run' && !$dry) {
                $dry = true;
            } elseif ($format === null && in_array($arg, ['--format=json', '--format=text'], true)) {
                $format = substr($arg, 9);
            } else {
                $file = null;
                break;
            }
        }
        if ($file === null || $file === '') {
            fwrite($err, 'Usage: ' . self::USAGE . PHP_EOL);
            return 2;
        }
        $input = $results = null;
        try {
            if (!stream_is_local($file) || !@is_file($file) || !($input = @fopen($file, 'rb'))) {
                throw new UnexpectedValueException('Cannot open CSV file.');
            }
            // An empty SQLite filename creates a private temporary database deleted on close.
            set_error_handler(static function (): never {
                throw new UnexpectedValueException('Cannot read or stage CSV file.');
            }, E_NOTICE | E_WARNING);
            try {
                $stage = FileStage::read($input, new PDO('sqlite:'));
            } finally {
                restore_error_handler();
            }
            $db = (new ConnectionFactory(DatabaseConfig::fromArray($env)))->connect();
            $results = tmpfile();
            if (!$results) {
                throw new RuntimeException('Cannot buffer results.');
            }
            $json = $format === 'json';
            $sink = static function (array $row) use ($results, $json): void {
                ['line' => $line, 'action' => $action, 'reason' => $reason] = $row;
                $chunk = $json
                    ? ($line === 1 ? '' : ',') . json_encode(compact('line', 'action', 'reason'), JSON_THROW_ON_ERROR)
                    : "$line $action $reason\n";
                if (fwrite($results, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Cannot buffer results.');
                }
            };
            (new Importer($db))->run($stage, $dry, $sink);
            $bytes = ftell($results);
            if (
                $bytes === false || !rewind($results)
                || ($json && @fwrite($out, '{"rows":[') !== 9)
                || @stream_copy_to_stream($results, $out) !== $bytes
                || ($json && @fwrite($out, "]}\n") !== 3)
                || !@fflush($out)
            ) {
                $status = $dry ? 'Dry run finished' : 'Import already committed';
                fwrite($err, "$status but writing results failed.\n");
                return 1;
            }
            return 0;
        } catch (UnexpectedValueException | ConfigurationException $error) {
            fwrite($err, $error->getMessage() . PHP_EOL);
        } catch (Throwable) {
            fwrite($err, "Import failed. Check the database connection, schema and temporary storage.\n");
        } finally {
            unset($stage);
            foreach ([$input, $results] as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }
        return 1;
    }
}
