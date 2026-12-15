# Design Decisions

This document records ambiguities and design choices resolved during implementation.

## Database Schema & Data Model

### 1. Enrolment Natural Key and Updatable Role

- **Ambiguity:** The brief lists `email`, `course_code`, and `role` (`student`, `teacher`, `assistant`), and specifies `role_conflict_in_file` when rows in the same file share an `email` and `course` with different roles, without stating whether `role` forms part of the database uniqueness key across imports.
- **Decision:** Enforce `UNIQUE (email, course_code)` (`uq_enrolments_email_course`) in `enrolments` and treat `role` as an updatable attribute. Use a surrogate `BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY` (`id`) as the physical row identifier.
- **Consequence:** One person holds a single enrolment record per course; subsequent exports with a newer (or equal) `source_updated_at` update the stored `role` in place rather than creating multiple enrolments for the same `(email, course_code)`.

- **Course codes:** Treat ASCII case and surrounding ASCII whitespace as insignificant. Preserve internal spacing, punctuation and non-ASCII letters. PostgreSQL checks the stored form using the C collation. Schema creation validates existing rows and fails transactionally if an old key needs manual reconciliation to avoid merging distinct enrolments silently.

### 2. Separate Normalized Name Columns vs Stored `display_name`

- **Ambiguity:** The brief states "Normalise display names before saving" while the input schema contains separate `first_name` and `last_name` columns.
- **Decision:** Store normalized `first_name` and `last_name` separately in `enrolments`, and compose `display_name` on read (`first_name || ' ' || last_name`).
- **Consequence:** Preserves field boundaries for accurate field-level comparisons and updates without losing which tokens belong to `first_name` versus `last_name`.

### 3. UTC Timestamps and Boundary Condition (`ends_at == starts_at`)

- **Ambiguity:** Input dates are local `Pacific/Auckland` ISO-8601 strings without offsets, and `ends_before_start` is an error, leaving sub-second precision and `ends_at == starts_at` unspecified.
- **Decision:** Store `starts_at`, `ends_at`, and `source_updated_at` as `TIMESTAMPTZ(6)` to preserve microsecond precision in UTC, set `SET TIME ZONE 'UTC'` on every database connection, and enforce `CHECK (ends_at >= starts_at)` so zero-duration enrolments (`ends_at == starts_at`) are valid.

### 4. `CHECK` Constraints for Enums Instead of Custom PostgreSQL `ENUM` Types

- **Decision:** Model `role` and `status` as `TEXT` columns enforced by `CHECK (role IN ('student', 'teacher', 'assistant'))` and `CHECK (status IN ('active', 'suspended'))`.
- **Rationale:** Keeps `CREATE TABLE IF NOT EXISTS` cleanly idempotent without requiring custom `pg_type` existence guards or enum migration friction while still enforcing strict domain validation at the database boundary.

### 5. Separate Persistence Audit Timestamps

- **Decision:** Include `created_at` and `updated_at` (`TIMESTAMPTZ(6) NOT NULL DEFAULT CURRENT_TIMESTAMP`) alongside `source_updated_at`.
- **Rationale:** Separates database write timestamps from the SIS export's `source_updated_at`. Re-applying unchanged rows does not touch `updated_at`.

## Configuration & Runtime Packaging

### 6. Explicit Required Database Configuration (No Hard-Coded Credentials)

- **Decision:** `DatabaseConfig` requires `DB_HOST`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD` from the environment (with `DB_PORT` defaulting to `5432` and optional `DB_SSLMODE`), throwing a `ConfigurationException` if any required setting is missing or invalid. `docker-compose.yml` supplies local Compose defaults via environment substitution (`${DB_USER:-sync}`, etc.), while PHP application code contains no fallback credentials.
- **Consequence:** Misconfigured environments fail fast with a non-zero exit code on `stderr`, and credentials are never included in error messages or DSN strings.

### 7. Idempotent Schema Creation Under Concurrency

- **Decision:** Wrap `CREATE TABLE IF NOT EXISTS enrolments (...)` inside a transaction guarded by `pg_advisory_xact_lock`.
- **Rationale:** Prevents PostgreSQL catalog race conditions (`pg_type_typname_nsp_index`) if multiple processes invoke `php bin/sync create-schema` concurrently against an empty database.

### 8. Container Dependency Packaging

- **Decision:** Build PHP dependencies into `/app/vendor` inside the `api` image from `composer.lock`, and avoid bind-mounting `./:/app` over `/app` in `docker-compose.yml`.
- **Rationale:** Ensures `docker compose up` / `docker compose run` works immediately from a clean checkout without requiring host-side Composer installs or masking container `vendor/` dependencies.

## File processing

### 9. Record boundaries and staging

Read UTF-8 once, stripping an initial BOM before interpreting quotes. Commas separate fields,
doubled quotes encode a quote and backslashes are literal. Count logical records after the header
from one, including blank records. Reject malformed quoting, invalid UTF-8, NUL bytes and missing
or repeated required headers as file errors. SQLite rolls back the entire stage on failure.
Store original field values in order, including extra columns, so later exports can preserve notes.

### 10. Validation order and local time

Missing fields take priority, followed by invalid email, invalid dates and reversed intervals.
The reason vocabulary lacks enum errors, so unsupported roles and statuses use `missing_field`
with the original value and field in the detail. Normalize names to NFC and collapse Unicode whitespace.
Accept local Auckland timestamps to minutes, optionally with seconds and up to six fractional digits
after seconds. Require exactly one UTC instant to round-trip through the zone. This rejects DST gaps,
overlaps and explicit offsets. Fixed-width UTC strings preserve chronological order to the microsecond.

### 11. First valid record per key

Invalid records cannot influence a group. Any role disagreement makes every valid member a conflict.
Otherwise compare each later timestamp to the first valid one. Older records are stale and equal or
newer ones are duplicates. Keeping the first timestamp fixed makes [10, 20, 15] yield one candidate
at 10 and two duplicates. With a stored timestamp of 15, a single file [10, 20] offers only 10 for
database comparison, so 15 survives. Splitting the records into successive files lets 20 advance the
stored timestamp and protects against a later 15 even when the payload at 20 was unchanged.

### 12. Database comparison and output

Compare winners in batches of 500 records. An equal timestamp with a changed payload updates
the row, so the last applied file wins ties. Missing keys in the input leave stored rows intact.
Dry runs use one read-only repeatable-read snapshot. Applies use read committed and acquire
the transaction advisory lock on hashtext('enrolments.import') before comparison, with a
five-second lock timeout. All import writers must cooperate. A dry run reserves no keys.
Buffer ordered output on disk until commit so a failed write cannot report partial success.
The CLI closes the temporary SQLite stage and output file on exit.

### 13. Failure boundaries

Accept LF and CRLF records. A bare CR outside quotes fails the file because silently
joining two records could drop enrolments. Quoted fields may still contain CR.
An output failure after commit returns exit 1 and identifies the committed import.
Inspect the database before retrying if another writer may have run.

The input contract specifies no course length or length error code. Preserve the complete
normalized key. PostgreSQL can reject very large, poorly compressible keys at index insertion.
A read-only preview can classify such a key as create. Apply then fails and rolls back the file.
Truncation could merge different courses. A business length limit and rejection code would
need agreement before enforcing a smaller domain.

### 14. Preview lifetime and consistency

Each upload builds a private SQLite file outside the document root. File-level records
and decisions occupy separate tables. The shared importer captures the stored business
fields and action in one query per batch under the same read-only snapshot. Audit columns
and surrogate IDs do not participate in the diff. A null snapshot for a winning key
records absence. File-level rejections never reach the database comparison.

Close the database before publishing it by rename. Readers reopen it read-only.
An expiry timestamp and 128 random bits identify each preview. The timestamp lets the
server return 410 after removing the file. Requests sweep expired previews, so physical
cleanup can lag expiry on an idle server. A failed build removes its pending file on
normal exception handling. Container removal clears local storage, including abandoned
files after an abrupt process termination. Multiple hosts would require shared storage.

### 15. Reject export

Stream all skips and conflicts in input order regardless of page filters.
Append line, action, reason and detail. Prefix a colliding name with sync_ repeatedly
until unique after trimming and case folding. Pad short records and give surplus fields
extra numbered columns to keep the metadata aligned. Preserve the original field values
and notes. CSV quoting and line endings may differ from the input.

### 16. Apply the reviewed version

The CLI and HTTP apply paths take the same PostgreSQL transaction advisory lock.
The importer recomputes decisions under that lock. Before each batch write, compare
the ordered line, action, reason and stored business snapshot against the preview.
This catches a changed name even when both versions say update with the same source
timestamp. It also detects insertions and deletions of relevant keys, including stale
winners. Unrelated keys have no effect. A mismatch rolls back the transaction and returns
409. A PostgreSQL lock timeout returns 503 after rollback. This assumes cooperating writers
use the same lock. Direct SQL writers do not participate in that coordination.

Refresh uses SQLite VACUUM INTO from the open read-only preview. Drop the copied decisions,
reuse the original staged records and file classifications, then publish new decisions under
a fresh ID and expiry. This uses additional disk space per active version. Existing readers
retain their original preview, even if another tab refreshes or applies.

### 17. Web review and container startup

The client uses the API's decisions. It replaces the displayed file, counts, page and
filters together after loading a preview. Page requests fetch 25 rows. Filters affect
only the list. The confirmation dialog shows the full create and update counts.
Requests disable conflicting controls until they finish. A stale preview blocks apply
until refresh. If the apply response is lost, require a fresh review because the write
may have committed. A confirmed lock timeout allows retrying the same ID.

Vite builds static assets in a Node stage using npm ci. Nginx serves them on localhost
and proxies the API on the same origin. The API waits for a healthy database and runs
schema creation before opening its port. The PHP development server uses four workers
to allow overlapping imports. This local stack has no public deployment or authentication
configuration. The browser stores the current preview ID only in memory. Use the Refresh
button to recompute a preview. Reloading the browser starts a new upload workflow.

### 18. Export scope and incomplete data

The brief calls the file authoritative but gives no deletion action, export scope or
way to distinguish a partial feed from a complete roster. Treat a valid winner as
authoritative for its email and course, subject to the stored timestamp. Do not infer
withdrawal from absence, an invalid row or a conflict. A complete replacement policy
would need a declared scope and explicit removal rules. Extra columns are evidence
for review and export, not business fields that trigger updates.

Report the first failing validation per record using the CLI reason vocabulary.
Timestamps on rejected rows may still be original text if validation stopped before
conversion. A local instant that would convert to UTC year 0000 is a bad date because
PostgreSQL cannot read that AD year in the emitted timestamp format.

### 19. Record and batch sizes

The total file limit alone cannot protect a 128 MiB PHP process from one huge field.
Limit a logical CSV record to 1 MiB before decoding. Count the header separately and
include newlines inside quoted fields. Reject the entire file on overflow, including
when a quoted value spans many physical lines.

Flush a batch at 500 rows or once normalized values and details reach 1 MiB, whichever
comes first. Original fields remain in staging. A small incoming row can replace a large
stored row, so consume comparison results in line order instead of collecting all old
values in a PHP array. The PostgreSQL driver can still buffer a batch outside PHP's
allocator. PHP peak allocation measurements exclude that memory and database or OS
memory. The load fixture represents ordinary enrolments. Peak use can vary with column
counts and field lengths.
