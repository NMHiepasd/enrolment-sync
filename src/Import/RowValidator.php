<?php

declare(strict_types=1);

namespace App\Import;

use Normalizer;
use UnexpectedValueException;

final class RowValidator
{
    private const FIELDS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];
    private const ENUMS = ['role' => ['student', 'teacher', 'assistant'], 'status' => ['active', 'suspended']];
    private array $columns = [];
    private AucklandTime $dates;

    public function __construct(array $header)
    {
        $this->dates = new AucklandTime();
        $names = array_map(static fn(string $name) => strtolower(trim($name)), $header);
        foreach (self::FIELDS as $field) {
            $matches = array_keys($names, $field, true);
            if (count($matches) !== 1) {
                throw new UnexpectedValueException("Expected exactly one $field column.");
            }
            $this->columns[$field] = $matches[0];
        }
    }

    /** @return array{array, ?string, ?string} Normalized fields, rejection reason and detail. */
    public function validate(array $raw): array
    {
        $row = [];
        foreach ($this->columns as $field => $index) {
            $value = $raw[$index] ?? '';
            $row[$field] = match ($field) {
                'first_name', 'last_name' => trim(
                    preg_replace('/\p{White_Space}+/u', ' ', Normalizer::normalize($value))
                ),
                'course_code' => strtoupper(trim($value, " \t\n\r\v\f")),
                'email', 'role', 'status' => strtolower(trim($value, " \t\n\r\v\f")),
                default => $value,
            };
        }
        foreach ($row as $field => $value) {
            if (trim($value, " \t\n\r\v\f") === '') {
                return [$row, 'missing_field', "Missing $field"];
            }
        }
        foreach (self::ENUMS as $field => $allowed) {
            if (!in_array($row[$field], $allowed, true)) {
                return [$row, 'missing_field', "Invalid $field: " . $raw[$this->columns[$field]]];
            }
        }
        if (!filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            return [$row, 'invalid_email', 'Invalid email'];
        }
        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $field) {
            $instant = $this->dates->toUtc($row[$field]);
            if ($instant === null) {
                return [$row, 'bad_date', "Invalid or ambiguous Auckland time in $field"];
            }
            $row[$field] = $instant;
        }
        if ($row['ends_at'] < $row['starts_at']) {
            return [$row, 'ends_before_start', 'ends_at precedes starts_at'];
        }
        return [$row, null, null];
    }
}
