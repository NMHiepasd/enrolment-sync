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

## Further Documentation

- [Design Decisions](DECISIONS.md)
- [Conventions](docs/CONVENTIONS.md)
