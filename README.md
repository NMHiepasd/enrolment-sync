# Enrolment Sync

## Overview

Enrolment Sync helps course administrators update course rosters from a CSV export
of a student information system (SIS). Before saving anything to PostgreSQL, you can
see who will be enrolled, whose details will change and which records need attention.

For example, if a student becomes a teaching assistant, the import updates their role
for that course. If the same export lists them as both a student and an assistant for
that course, the preview flags both rows as conflicts. You can apply the other changes
and download the conflicting rows in `rejects.csv` to correct at the source.

The importer matches enrolments by normalized email and course code. It preserves
newer stored data and leaves enrolments missing from the export untouched. Reapplying
the same file without intervening changes leaves stored values unchanged.

Use the [web app](#quick-start) for interactive review, the [CLI](#command-line) for
scripts or the [HTTP API](#http-api) to integrate the same workflow into another tool.

## Quick start

Install Docker with Compose and use Linux containers. Run this from the repository root:

```sh
docker compose up --build -d --wait
```

Open [Enrolment Sync](http://127.0.0.1:5173). Compose starts PostgreSQL, initializes
the schema and starts the API before serving the web app. No local PHP, Composer or
Node.js installation is needed to run the app. If ports 5432 or 5173 are busy, see
[Configuration](#configuration).

### Try the sample

1. Select **Download sample CSV** and drop the file onto the upload area, or choose
   [the sample in this repository](sample/enrolments_sample.csv). Uploading creates a
   preview and leaves the database unchanged.
2. On an empty database, the 36 records should produce the following results.

   | Action | Count | What to check |
   |---|---:|---|
   | Create | 32 | These enrolments will be added. |
   | Update | 0 | No stored enrolments exist yet. |
   | Unchanged | 0 | No rows match an existing enrolment. |
   | Skip | 2 | Record 5 has an invalid email. Record 10 lacks a last name. |
   | Conflict | 2 | Records 15 and 16 assign different roles to the same person and course. |

3. Select **Conflict** and open **Details** to inspect the original fields. Select
   **All rows** to clear filters. **Download rejects** includes all four skipped and
   conflicting rows, even when the list is filtered.
4. Select **Apply changes** and **Confirm apply**. This writes all creates and updates
   in the file, including those outside the current filter. The result shows 32 created.
5. Start a new import with the same file. Expect 32 unchanged, two skips and two conflicts.

To try concurrent edits, upload the sample in two tabs **before** step 4. After applying
in one tab, the other tab's preview is stale. Select **Refresh** there to see the latest
values without uploading again. Reloading the browser starts a new workflow.

Run `docker compose down` to stop the stack. The database volume persists for the same
Compose project. Removing the API container discards its temporary previews.

## CSV format

Use UTF-8 with comma-separated fields and LF or CRLF line endings. The first row must
contain each required column once. Column order can vary. Extra fields such as `notes`
are retained for review and reject downloads.

| Required columns | Accepted values |
|---|---|
| `email` | A valid email address. Surrounding whitespace and case are ignored. |
| `first_name`, `last_name` | Both names are required. The importer normalizes Unicode and collapses whitespace. |
| `course_code` | A non-empty code. ASCII letters are stored in uppercase. |
| `role` | `student`, `teacher` or `assistant` |
| `status` | `active` or `suspended` |
| `starts_at`, `ends_at`, `source_updated_at` | Auckland local times such as `2026-03-11T09:00:00`. The end may equal the start. |

Use `YYYY-MM-DDTHH:MM` with optional seconds and up to six fractional digits after
the seconds. Omit time zone offsets. Ambiguous or nonexistent times during daylight
saving transitions are rejected. PostgreSQL stores the corresponding UTC instants.

Record numbers start at 1 after the header. Invalid records are excluded before
checking roles and duplicates. For a single role, the first valid record per email
and course wins. If its source timestamp matches the stored timestamp but the payload
differs, the incoming values win. See [Design decisions](DECISIONS.md) for the full rules.

Each logical CSV record, including the header, is limited to **1 MiB**. This includes
quotes, delimiters and embedded newlines, excluding the initial BOM and final record
separator. An oversized record or malformed CSV fails the whole file. HTTP uploads
also have a 100 MiB file limit and a 105 MiB request limit.

## Command line

The PHP 8.4 CLI and HTTP API share the same [importer](src/Import/Importer.php).
If the web stack is running, skip this CLI-only setup:

```sh
docker compose build api
docker compose up -d db --wait
docker compose run --rm api php bin/sync create-schema
```

Running `create-schema` again preserves existing enrolments. To inspect the schema
with the default credentials, run `docker compose exec -T db psql -U sync -d sync -c '\d+ enrolments'`.

### Preview without writing

```sh
docker compose run --rm -T api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
```

JSON contains one ordered result per record. For a file with one new enrolment:

```json
{"rows":[{"line":1,"action":"create","reason":"ok"}]}
```

### Apply and check a second import

Omitting `--dry-run` writes changes. The CLI compares against the database at the
time it runs. It does not reserve the state seen in a previous dry run.

```sh
docker compose run --rm -T api php bin/sync import --file sample/enrolments_sample.csv --format=json
docker compose run --rm -T api php bin/sync import --file sample/enrolments_sample.csv --format=text
```

On an empty database the first apply creates 32 enrolments. If you already applied
the sample in the web app, both commands report 32 unchanged. Text is the default
and prints one line per record, for example `5 skip invalid_email`.

Paths are relative to the container. To preview your own file, replace the absolute
host path in this command:

```sh
docker compose run --rm -T -v "/absolute/path/export.csv:/input.csv:ro" api php bin/sync import --file /input.csv --dry-run
```

Results go to stdout and errors to stderr. Exit code 0 means the command completed,
including runs with skipped or conflicting rows. Code 1 indicates a file, configuration,
database or output failure. Code 2 indicates invalid arguments. If writing the result
fails after commit, check the database before retrying.

## HTTP API

The web app and API share the same port. The following paths are relative to
`http://127.0.0.1:5173` by default. This local development stack has no authentication.
Keep preview URLs private.

| Method and path | Result |
|---|---|
| `POST /api/previews` | Send a multipart field named `file`. Returns 201 with `preview_id`, `expires_at`, `total` and action counts in `summary`. |
| `GET /api/previews/{id}` | Returns the summary, original header, matched count and a page of rows with incoming values, stored values, action, reason and detail. |
| `GET /api/previews/{id}/rejects.csv` | Downloads all skips and conflicts in input order. |
| `POST /api/previews/{id}/refresh` | Returns 201 with a new preview ID using the staged file and current database values. |
| `POST /api/previews/{id}/apply` | Returns 200 with the reviewed ID and summary after committing all changes together. |

Pages start at 1. The API defaults to 50 rows per page and allows up to 100. The web
app requests 25. The `action` and `reason` filters intersect. Previews expire after
30 minutes. Refresh and apply take an empty request body.

### PowerShell example

Run from the repository root with the web stack running. Adjust the port if needed.

```powershell
$base = 'http://127.0.0.1:5173/api/previews'
$preview = curl.exe -fsS -F 'file=@sample/enrolments_sample.csv' $base | ConvertFrom-Json
$preview.summary
$url = "$base/$($preview.preview_id)"
(Invoke-RestMethod "${url}?action=conflict&page=1&page_size=2").rows
curl.exe -fsS "$url/rejects.csv" -o "$env:TEMP/enrolment-rejects.csv"
Import-Csv "$env:TEMP/enrolment-rejects.csv" | Format-Table line,action,reason,detail
```

After reviewing the preview, run `Invoke-RestMethod -Method Post "$url/apply"` to
commit it. Reject exports preserve original cell values, including formulas. Import
untrusted CSV as text when using spreadsheet software.

### Recovering from errors

| HTTP status | Next step |
|---|---|
| 400 | Check the upload field and query parameters. |
| 404 / 410 | The ID is unknown or expired. Upload the file again. |
| 409 | A relevant enrolment changed. Refresh and review the new ID before applying. |
| 413 / 422 | Reduce the upload size or correct the CSV error reported in the response. |
| 503 | The import lock timed out. Retry the same ID while it remains valid. |
| 500 | Check the API logs, database connection and temporary storage. |

If an apply response is lost, refresh before deciding whether to retry. To refresh in
PowerShell, run `$latest = Invoke-RestMethod -Method Post "$url/refresh"` and use
`$latest.preview_id` for subsequent requests.

## Configuration

Compose supplies local defaults to the CLI and HTTP API. Set overrides in your shell
or a local `.env` file before starting Compose. Use a new project name for a fresh
database. Changing the initialization variables does not reset an existing volume.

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

For example, in PowerShell, run the following **before** the quick start to use
a separate project, a dynamically assigned database port and a different web port:

```powershell
$env:COMPOSE_PROJECT_NAME = 'enrolment-demo'
$env:DB_HOST_PORT = '0'
$env:WEB_PORT = '5174'
```

Open [the alternate web address](http://127.0.0.1:5174) and use the same terminal
for subsequent Compose commands.

## Tests and benchmark

Run the PHP suite, browser tests and CLI benchmark **one at a time**. Integration
tests use disposable PostgreSQL schemas and require permission to create them.
Imports share a database-wide advisory lock across schemas. Rebuild the images
after editing code or tests because Docker copies the files into the images.

### Backend

With the stack running, run the full suite including the 200,000-row HTTP test,
then check PSR-12 style:

```sh
docker compose run --rm --no-deps -e HTTP_LOAD_TEST=1 api vendor/bin/phpunit
docker compose run --rm --no-deps api vendor/bin/phpcs
```

Omit `HTTP_LOAD_TEST=1` for a shorter suite. To run unit tests without PostgreSQL:

```sh
docker compose run --rm --no-deps api vendor/bin/phpunit --testsuite Unit
```

### Browser tests and frontend build

The browser tests apply the sample. Start a fresh Compose project with an empty database
and leave it running. In another terminal with Node 22, from the repository root:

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

### CLI benchmark and concurrency

```sh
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

#### Observed results

Docker Linux x86_64, 8 logical CPUs, PHP 8.4.28, PostgreSQL 16.16.
Input was 24,088,984 bytes. Each JSON output was 9,488,948 bytes.

| Run | Dry run | Apply | PHP peak per process | Sampled temporary peak (dry / apply bytes) |
|---|---:|---:|---:|---:|
| Initial (0c2bf6a) | 38.018 s | 57.764 s | 4 MiB | 128,438,483 / 128,510,504 |
| After review (042bd29 core) | 67.077 s | 59.539 s | 4 MiB | 128,510,504 / 128,510,504 |
| Final review (d899df7 core) | 12.438 s | 16.409 s | 4 MiB | 128,390,483 / 128,486,483 |

These are individual runs under varying host load. The final run followed the browser
suite and did not overlap with any other import tests. Times are not directly comparable.

## How it works

The React and TypeScript UI displays decisions from the PHP API. Nginx serves the
Vite build and forwards API requests to four PHP workers. The CLI and API both
[stage the CSV](src/Import/FileStage.php) in SQLite on disk, then compare valid
records with PostgreSQL 16 in bounded batches. A web preview stores the values
seen during comparison. Apply checks them again under the import lock and rolls
back the whole transaction if a relevant value has changed.

See [Design decisions](DECISIONS.md), [AI usage](AI_USAGE.md) and
[Development conventions](docs/CONVENTIONS.md).
