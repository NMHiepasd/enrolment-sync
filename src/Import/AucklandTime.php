<?php

declare(strict_types=1);

namespace App\Import;

use DateTimeImmutable;
use DateTimeZone;

final class AucklandTime
{
    private DateTimeZone $zone;
    private DateTimeZone $utc;

    public function __construct()
    {
        $this->zone = new DateTimeZone('Pacific/Auckland');
        $this->utc = new DateTimeZone('UTC');
    }

    public function toUtc(string $value): ?string
    {
        if (!preg_match('/^[0-9]{4}-\d\d-\d\dT\d\d:\d\d(?::\d\d(?:\.\d{1,6})?)?$/D', $value)) {
            return null;
        }
        [$seconds, $fraction] = array_pad(explode('.', $value), 2, '');
        if (strlen($seconds) === 16) {
            $seconds .= ':00';
        }
        $format = 'Y-m-d\TH:i:s';
        $wall = DateTimeImmutable::createFromFormat('!' . $format, $seconds, $this->utc);
        if (!$wall || $wall->format($format) !== $seconds || str_starts_with($seconds, '0000')) {
            return null;
        }

        // A day either side covers every Auckland offset. Round-trip each distinct candidate.
        $time = $wall->getTimestamp();
        $changes = $this->zone->getTransitions($time - 86400, $time + 86400);
        $match = null;
        foreach (array_unique(array_column($changes, 'offset')) as $offset) {
            $candidate = $wall->setTimestamp($time - $offset);
            if ($candidate->setTimezone($this->zone)->format($format) === $seconds) {
                // Auckland midnight near the start of year 1 can underflow PostgreSQL's AD range.
                if ($match !== null || $candidate->format('Y') === '0000') {
                    return null;
                }
                $match = $candidate->format($format) . '.' . str_pad($fraction, 6, '0') . 'Z';
            }
        }
        return $match;
    }
}
