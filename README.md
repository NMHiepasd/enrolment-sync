# Enrolment Sync

CLI, HTTP API, and Web UI tool for validating, diffing, and syncing SIS CSV enrolment exports into PostgreSQL 16 using a shared PHP 8.4 core.

> Schema creation and CLI imports are available. HTTP and Web UI are pending.

## Overview

- **PHP Runtime:** PHP 8.4 (`php:8.4-cli`) with `pdo_pgsql`, `pdo_sqlite`, `intl`, `mbstring`, and Composer dependencies baked into the `api` image from `composer.lock` (no host bind-mount masking `/app/vendor`).
- **Database:** PostgreSQL 16 (`postgres:16`) storing the `enrolments` table with UTC `TIMESTAMPTZ(6)` timestamps, unique constraint on `(email, course_code)`, and `CHECK` constraints for `role`, `status`, non-blank normalized fields, and date ordering (`ends_at >= starts_at`).
- **Configuration:** All database connection settings are loaded from environment variables with no hard-coded fallback credentials in application code.

## Setup & Running from Containers

### 1. Build the PHP 8.4 `api` image and start PostgreSQL 16

```sh
docker compose build api
docker compose up -d db --wait
```

### 2. Initialize the schema (idempotent)

```sh
docker compose run --rm api php bin/sync create-schema
```

Running `create-schema` repeatedly against an existing database is safe and preserves all existing rows.

You can also run the full Compose initialization flow:

```sh
docker compose up api
```

### 3. Run the automated test suite and code style check

Run unit and PostgreSQL integration tests inside the `api` container:

```sh
docker compose run --rm api vendor/bin/phpunit --testdox
```

Run only unit tests (no database connection required):

```sh
docker compose run --rm api vendor/bin/phpunit --testsuite Unit
```

Verify PSR-12 coding style:

```sh
docker compose run --rm api vendor/bin/phpcs
```

### 4. Inspect the schema in PostgreSQL

```sh
docker compose exec -T db psql -U sync -d sync -c '\d+ enrolments'
```

## Check file-level decisions

Rebuild after source or test changes because Docker copies both into the image.

```sh
docker compose build api
docker compose run --rm --no-deps api vendor/bin/phpunit --filter FileStageTest --testdox
```

Pass a readable binary stream and a fresh private SQLite PDO connection to
`App\Import\FileStage::read($stream, $db)`. The caller owns both resources and the staging file.
`header()` returns the original column names. Iterate `rows()` in record order for the raw fields,
normalized values, action, reason and detail. A null action marks a candidate for database comparison.
The sample has 32 candidates, two skips (5 and 10) and two conflicts (15 and 16).
This step never accesses PostgreSQL.

## Configuration

The `api` CLI reads database connection settings strictly from environment variables:

| Variable | Required | Default in `docker-compose.yml` | Description |
|---|---|---|---|
| `DB_HOST` | Yes | `db` | PostgreSQL hostname |
| `DB_PORT` | No (defaults to `5432` in PHP) | `5432` | PostgreSQL TCP port (`1`–`65535`) |
| `DB_NAME` | Yes | `sync` | PostgreSQL database name |
| `DB_USER` | Yes | `sync` | PostgreSQL username |
| `DB_PASSWORD` | Yes | `sync` | PostgreSQL password |
| `DB_SSLMODE` | No | `prefer` | Optional `libpq` SSL mode (`disable`, `allow`, `prefer`, `require`, `verify-ca`, `verify-full`) |
| `DB_HOST_PORT` | No (Compose only) | `5432` | Host port mapped to container PostgreSQL port `5432` |

After trimming, DB_HOST and DB_NAME must be single DSN values without ASCII whitespace, control characters, semicolons, single quotes or backslashes. Passwords may contain spaces.

Example running against custom credentials and a fresh Compose project:

```sh
DB_USER=custom_user DB_PASSWORD=custom_pass DB_NAME=custom_db DB_HOST_PORT=5439 \
  docker compose -p enrolment-sync-custom up -d db --wait
DB_USER=custom_user DB_PASSWORD=custom_pass DB_NAME=custom_db DB_HOST_PORT=5439 \
  docker compose -p enrolment-sync-custom run --rm api php bin/sync create-schema
```

## Preview and apply

After setup, run these commands against an empty test database.

```sh
docker compose run --rm -T api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
docker compose run --rm -T api php bin/sync import --file sample/enrolments_sample.csv --format=json
docker compose run --rm -T api php bin/sync import --file sample/enrolments_sample.csv --format=text
```

The first two commands report 32 creates. Only the second writes them. The third reports
32 unchanged. All three skip records 5 and 10 and flag conflicts on 15 and 16.
Text (default) prints one space-separated line number, action and reason per record.
JSON wraps the ordered records in a single `rows` array. File paths are inside the container.
Mount another input with `-v "/absolute/path/export.csv:/input.csv:ro"` before `api`
and use `--file /input.csv`. File failures exit 1. Row skips and conflicts exit 0.

## CLI Reference

```sh
php bin/sync create-schema
php bin/sync import --file <csv> [--dry-run] [--format=json|text]
php bin/sync --help
```

- Writes normal status output to `stdout` and configuration, argument, or database errors to `stderr` with non-zero exit codes (`1` for configuration/database errors, `2` for invalid CLI usage).

## Reproduce the CLI load and concurrency checks

Use the Linux Compose image with PostgreSQL running. Rebuild after changing tests.
The benchmark and import tests create disposable schemas and require schema creation privileges.

```sh
docker compose build api
docker compose up -d db --wait
docker compose run --rm -T api vendor/bin/phpunit --filter ImportTest --testdox
docker compose run --rm -T api php tests/benchmark.php
```

The rollback test trips a trigger on record 501 only after 500 rows are visible.
A sequence proves the trigger fired even though the transaction rolled back.
The timeout test holds the import lock for the five-second wait, checks for zero writes,
then releases it and retries. The overlap test pauses a newer writer in a trigger,
observes both CLI sessions waiting through PostgreSQL and releases the writer.
The older file must report stale and retain the newer timestamp.

The benchmark derives 200,000 rows from the sample. Records 1 and 200,000 disagree
on role. Both must conflict and every other record must be a create. The runner checks
the entire JSON byte stream in order, zero rows after preview, 199,998 rows after apply,
absence of the conflicted key and cleanup of the private temporary directory.
Each child runs the real CLI with a 128M PHP limit. Timing includes staging and output
but excludes fixture generation and verification. PHP peak measures allocated memory.
Temporary file sizes include SQLite staging and buffered results, sampled through Linux
file descriptors every 50 ms. Short peaks may be missed. Input and stdout are separate.

### Observed results

Docker Linux x86_64, 8 logical CPUs, PHP 8.4.28, PostgreSQL 16.16.
Input was 24,088,984 bytes. Each JSON output was 9,488,948 bytes.

| Run | Dry run | Apply | PHP peak per process | Sampled temporary peak (dry / apply bytes) |
|---|---:|---:|---:|---:|
| Initial (0c2bf6a) | 38.018 s | 57.764 s | 4 MiB | 128,438,483 / 128,510,504 |
| After review (042bd29 core) | 67.077 s | 59.539 s | 4 MiB | 128,510,504 / 128,510,504 |

These are individual runs under varying host load. No performance tuning was applied.

## Further Documentation

- [Design Decisions](DECISIONS.md)
- [Conventions](docs/CONVENTIONS.md)
