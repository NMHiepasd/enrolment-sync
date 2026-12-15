<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use Throwable;

/**
 * Applies idempotent PostgreSQL schema creation for enrolments.
 */
final readonly class SchemaManager
{
    private const int SCHEMA_LOCK_KEY = 918273645;

    public function __construct(
        private PDO $pdo,
    ) {
    }

    /**
     * Create the enrolments table and constraints idempotently.
     */
    public function createSchema(): void
    {
        $startedTransaction = false;
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $startedTransaction = true;
        }

        try {
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $stmt = $this->pdo->prepare('SELECT pg_advisory_xact_lock(:key)');
                $stmt->execute(['key' => self::SCHEMA_LOCK_KEY]);
            }

            $this->pdo->exec(self::schemaSql());

            if ($startedTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    public static function schemaSql(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS enrolments (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    email TEXT NOT NULL,
    first_name TEXT NOT NULL,
    last_name TEXT NOT NULL,
    course_code TEXT NOT NULL,
    role TEXT NOT NULL,
    starts_at TIMESTAMPTZ(6) NOT NULL,
    ends_at TIMESTAMPTZ(6) NOT NULL,
    status TEXT NOT NULL,
    source_updated_at TIMESTAMPTZ(6) NOT NULL,
    created_at TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_enrolments_email_course UNIQUE (email, course_code),
    CONSTRAINT chk_enrolments_email_not_blank CHECK (btrim(email) <> ''),
    CONSTRAINT chk_enrolments_email_normalized CHECK (email = lower(btrim(email))),
    CONSTRAINT chk_enrolments_first_name_not_blank CHECK (btrim(first_name) <> ''),
    CONSTRAINT chk_enrolments_last_name_not_blank CHECK (btrim(last_name) <> ''),
    CONSTRAINT chk_enrolments_course_code_not_blank CHECK (btrim(course_code) <> ''),
    CONSTRAINT chk_enrolments_role CHECK (role IN ('student', 'teacher', 'assistant')),
    CONSTRAINT chk_enrolments_status CHECK (status IN ('active', 'suspended')),
    CONSTRAINT chk_enrolments_date_range CHECK (ends_at >= starts_at)
);

-- Apply the same check to installations created before course normalization.
DO $migration$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conrelid = 'enrolments'::regclass
          AND conname = 'chk_enrolments_course_code_normalized'
    ) THEN
        ALTER TABLE enrolments ADD CONSTRAINT chk_enrolments_course_code_normalized
            CHECK (course_code COLLATE "C" !~ '[a-z]|^[[:space:]]|[[:space:]]$');
    END IF;
END
$migration$;
SQL;
    }
}
