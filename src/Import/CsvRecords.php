<?php

declare(strict_types=1);

namespace App\Import;

use Generator;
use UnexpectedValueException;

final class CsvRecords
{
    private const MAX_BYTES = 1048576;

    /** @param resource $stream */
    public static function read($stream): Generator
    {
        $record = '';
        $quoted = false;
        $first = true;
        $number = 0;
        // Bound physical reads too. Allow a leading BOM and the final CRLF.
        while (($line = fgets($stream, self::MAX_BYTES + 6)) !== false) {
            if ($first && str_starts_with($line, "\xEF\xBB\xBF")) {
                $line = substr($line, 3);
            }
            $first = false;
            if (strlen($record) + strlen(rtrim($line, "\r\n")) > self::MAX_BYTES) {
                $where = $number === 0 ? 'header' : "record $number";
                throw new UnexpectedValueException("CSV $where exceeds the 1 MiB limit.");
            }
            if (!mb_check_encoding($line, 'UTF-8') || str_contains($line, "\0")) {
                throw new UnexpectedValueException('Expected UTF-8 CSV text without NUL bytes.');
            }

            // PHP accepts unterminated quoted fields at EOF. Check boundaries before decoding.
            $record .= $line;
            $start = true;
            $closed = false;
            for ($i = 0, $length = strlen($line); $i < $length; $i++) {
                $char = $line[$i];
                if ($quoted) {
                    if ($char === '"') {
                        if (($line[$i + 1] ?? '') === '"') {
                            $i++;
                        } else {
                            $quoted = false;
                            $closed = true;
                        }
                    }
                } elseif ($char === "\r" && ($line[$i + 1] ?? '') !== "\n") {
                    throw new UnexpectedValueException('Expected LF or CRLF between CSV records.');
                } elseif ($char === ',') {
                    $start = true;
                    $closed = false;
                } elseif ($char === '"' && $start) {
                    $quoted = true;
                    $start = false;
                } elseif ($char === '"' || ($closed && !str_contains("\r\n", $char))) {
                    throw new UnexpectedValueException('Malformed CSV quoting.');
                } else {
                    $start = false;
                }
            }
            if (!$quoted) {
                $body = rtrim($record, "\r\n");
                yield $body === '' ? [''] : str_getcsv($body, escape: '');
                $number++;
                $record = '';
            }
        }
        if (!feof($stream) || $quoted || $first) {
            throw new UnexpectedValueException('Unreadable CSV, missing header or incomplete record.');
        }
    }
}
