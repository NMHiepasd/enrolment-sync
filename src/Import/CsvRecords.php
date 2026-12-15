<?php

declare(strict_types=1);

namespace App\Import;

use Generator;
use UnexpectedValueException;

final class CsvRecords
{
    /** @param resource $stream */
    public static function read($stream): Generator
    {
        $record = '';
        $quoted = false;
        $first = true;
        while (($line = fgets($stream)) !== false) {
            if ($first && str_starts_with($line, "\xEF\xBB\xBF")) {
                $line = substr($line, 3);
            }
            $first = false;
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
                $record = '';
            }
        }
        if (!feof($stream) || $quoted || $first) {
            throw new UnexpectedValueException('Unreadable CSV, missing header or incomplete record.');
        }
    }
}
