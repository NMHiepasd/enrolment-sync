# Enrolment Sync

CLI, HTTP API, and Web UI tool for validating, diffing, and syncing SIS CSV enrolment exports into PostgreSQL 16 using a shared PHP 8.4 core.

## Start the web application

From the repository root with Docker Compose running Linux containers:

```sh
docker compose up --build
```

Open [Enrolment Sync](http://127.0.0.1:5173) once the web service starts.
PostgreSQL becomes healthy first. The API creates the schema and starts four PHP workers.
Nginx serves the compiled React app and proxies `/api/` to that API. No host PHP, Node
or manual schema setup is needed. Use a free `DB_HOST_PORT` or set it to 0 if 5432 is busy.
For a fresh local review in PowerShell, set these before running Compose:

```powershell
$env:COMPOSE_PROJECT_NAME = 'enrolment-review7'
$env:DB_HOST_PORT = '0'
```

1. Download the sample CSV from the upload screen. Drop it on the target or choose the file.
2. On a new database, expect 32 creates, 2 skips and 2 conflicts. Select Conflict to see
   records 15 and 16. Open Details for the reason, stored values and original fields.
3. Select All rows to clear filters. Filter by Invalid email to see record 5. Download
   rejects to get records 5, 10, 15 and 16 regardless of the current filter.
4. Upload the same file in a second tab before applying in the first. Confirming Apply
   changes commits every create and update in the file. Expect 32 creates in the result.
5. Try applying the second tab. It should report a stale preview. Select Refresh to
   see 32 unchanged without uploading again. A lock timeout instead offers Retry apply.

Use Ctrl+C then `docker compose down` to stop and remove containers. The database volume
persists. Starting the same project again preserves enrolments. Removing the API container
discards its temporary previews. This is an unauthenticated local development stack.

## Overview

- **PHP Runtime:** PHP 8.4 (`php:8.4-cli`) with `pdo_pgsql`, `pdo_sqlite`, `intl`, `mbstring`, and Composer dependencies baked into the `api` image from `composer.lock` (no host bind-mount masking `/app/vendor`).
- **Database:** PostgreSQL 16 (`postgres:16`) storing the `enrolments` table with UTC `TIMESTAMPTZ(6)` timestamps, unique constraint on `(email, course_code)`, and `CHECK` constraints for `role`, `status`, non-blank normalized fields, and date ordering (`ends_at >= starts_at`).
- **Configuration:** All database connection settings are loaded from environment variables with no hard-coded fallback credentials in application code.

## CLI-only setup and backend tests

Both the CLI and web importer accept UTF-8 CSV with LF or CRLF line endings.
Each logical record, including the header, can contain at most 1 MiB of CSV bytes.
This counts delimiters, quotes and embedded newlines, excluding the initial BOM and
the final record separator. An oversized record fails the entire file before any
enrolments are changed. The CLI reports the record on stderr and exits 1. HTTP returns
422 for this file error. The separate HTTP upload limit is 100 MiB.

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
| `WEB_PORT` | No (Compose only) | `5173` | Localhost port for the web UI and same-origin HTTP API |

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
| Final review (d899df7 core) | 12.438 s | 16.409 s | 4 MiB | 128,390,483 / 128,486,483 |

These are individual runs under varying host load. The final run followed the browser
suite and did not overlap with any other import tests. Times are not directly comparable.

## Preview and apply over HTTP

After building the image, starting PostgreSQL and creating the schema, run the development
server in the foreground. Keep the container running for the lifetime of the preview.

```sh
docker compose run --rm --no-deps -e PHP_CLI_SERVER_WORKERS=4 -p 127.0.0.1:8080:8080 api php -S 0.0.0.0:8080 -t public public/index.php
```

From another PowerShell terminal in the repository root:

```powershell
$base = 'http://127.0.0.1:8080/api/previews'
$preview = curl.exe -fsS -F 'file=@sample/enrolments_sample.csv' $base | ConvertFrom-Json
$preview.summary
$url = "$base/$($preview.preview_id)"
Invoke-RestMethod "${url}?action=conflict&page=1&page_size=2" | Select-Object -ExpandProperty rows
Invoke-RestMethod "${url}?reason=invalid_email" | Select-Object -ExpandProperty rows
curl.exe -fsS "$url/rejects.csv" -o "$env:TEMP/enrolment-rejects.csv"
Import-Csv "$env:TEMP/enrolment-rejects.csv" | Format-Table line,action,reason,detail
```

- POST multipart `file` returns 201 with `preview_id`, UTC `expires_at`, `total` and
  a `summary` count for every action. On an empty database expect 32 creates, 2 skips
  and 2 conflicts. Neither preview nor download changes PostgreSQL.
- GET the ID to retrieve the same summary plus original header, matched count and ordered
  rows with raw fields, normalized values, stored values before comparison, action, reason
  and detail. The stored value is null for new keys and records excluded by file rules.
  Pages start at 1 with 50 records by default, maximum 100. Action and reason filters intersect.
  The sample conflict records are 15 and 16. Invalid email is record 5.
- GET the ID followed by `/rejects.csv` for all skips and conflicts (sample records 5, 10,
  15 and 16). Import as text when viewing untrusted CSV in a spreadsheet. Original values
  including formulas are preserved.
- Errors return a JSON `error` message. Missing or incomplete uploads and invalid filters
  return 400, unknown IDs 404, expired IDs 410, oversized uploads 413 (100 MiB file,
  105 MiB request), malformed CSV 422 and server failures 500.
- This local development server has no authentication. Keep the URL private.
  Previews expire 30 minutes after completion. Removing the container discards its previews.

### Apply and refresh

Both operations use POST with an empty body. The ID in the URL selects the immutable
preview. Review the rows before applying. The following PowerShell example continues
from the sample above and writes 32 enrolments to an initially empty test database.

```powershell
$tabB = Invoke-RestMethod -Method Post "$url/refresh"
$tabB.preview_id -ne $preview.preview_id
$urlB = "$base/$($tabB.preview_id)"
(Invoke-RestMethod $urlB).summary
(Invoke-RestMethod -Method Post "$urlB/apply").summary
curl.exe -sS -X POST -w ' HTTP %{http_code}' "$url/apply"
$latest = Invoke-RestMethod -Method Post "$url/refresh"
$latest.summary
```

| Endpoint | Success | When to use |
|---|---|---|
| POST /api/previews/{id}/refresh | 201 with a new ID and summary | Recompute from staged records against current data without another upload. |
| POST /api/previews/{id}/apply | 200 with the reviewed ID and summary | Commit the reviewed creates and updates together. |

The two IDs initially show 32 creates. After applying B, A still displays the original
preview. Applying A returns 409 and rolls back all batches. Refresh A and review the new ID.
It should show 32 unchanged, two skips and two conflicts. An apply that changed the database
also makes its own original snapshot stale. After a lost response, refresh before deciding
whether to retry. A 503 lock timeout allows retrying the same ID while valid. The retry
still checks for changes. A 410 requires uploading the file again.

### HTTP integration tests

To include the 101 MiB and 106 MiB requests and the 200,000-row HTTP upload, refresh and apply, run:

```sh
docker compose run --rm --no-deps -e HTTP_LOAD_TEST=1 api vendor/bin/phpunit --filter PreviewTest --testdox
```

The default suite skips the large HTTP test. The tests start a private server and use
curl inside the PHP image. They do not need a host port or an existing preview.

## Browser tests and frontend build

The browser tests apply the sample. Use an empty, dedicated Compose project and keep
it running. Run the browser suite, PHP integration suite and CLI benchmark one at a
time. They share a database-wide import lock even when using separate test schemas.
In another terminal with Node 22, from the repository root:

```sh
cd web
npm ci
npm run build
npx playwright install chromium
npm test
```

The build checks TypeScript in strict mode before Vite bundles the app.
Set `BROWSER_CHANNEL=msedge` to use an installed Microsoft Edge instead of installing
Chromium. Set `TEST_URL` if using a different port. Set `UI_LOAD_TEST=1` before
running the suite to include a 200,000-row browser upload and check both distant conflicts.
The browser suite simulates the first 503 to exercise the retry control. The retry,
two-tab conflict, refresh, filters and downloads use the live API. The PHP integration
suite separately holds a real PostgreSQL lock to check the timeout response.

## Further Documentation

- [Design Decisions](DECISIONS.md)
- [Conventions](docs/CONVENTIONS.md)
