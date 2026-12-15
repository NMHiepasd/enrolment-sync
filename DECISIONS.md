# Enrolment Sync design decisions

The central question is what an export is allowed to change. A file can correct an
enrolment, repeat an earlier export or contain conflicting records. The importer
first decides which records are eligible, then compares each eligible record with
PostgreSQL. A web apply also checks that the user reviewed the current values.

See the [README](README.md) for setup, commands and benchmark results.

## 1. What does the file authorize?

### Missing enrolments stay in the database

The brief calls the file the source of truth, but it gives no way to identify a
complete roster, specify its scope or request a deletion. An export for one course
could omit every student in another course.

Each valid, eligible record is authoritative for its own email and course, subject
to the source timestamp. An omitted, invalid or conflicting record cannot remove
or suspend a stored enrolment. To suspend someone, the export must supply an
eligible row with `status=suspended`. Supporting full replacement would require
an explicit scope and a rule for withdrawals.

### One person can have one role per course

The brief defines conflicting roles within a file but leaves role changes across
files open. The business key is the normalized pair `(email, course_code)`.
PostgreSQL enforces it with a unique constraint. The generated `id` identifies
the stored row and stays stable when a role changes.

- If a later export changes a student to an assistant, an eligible update changes
  the existing enrolment.
- If one export lists both roles for the same key, every valid row for that key
  is a conflict. Choosing one could grant the wrong role.
- The same email in another course is a separate enrolment. Names belong to each
  enrolment, so a name correction in one course does not propagate to others.

## 2. How do records become eligible?

### Count CSV records, including blank ones

A quoted field can span several physical lines. The `line` reported by the CLI,
preview and reject export counts logical records from 1 after the header.
A multiline record followed by a blank record and a valid record yields lines
1, 2 and 3. Line 2 is skipped with `missing_field`. A final newline adds no record.

The [CSV reader](src/Import/CsvRecords.php) accepts UTF-8, strips an initial BOM
before parsing quotes and accepts LF or CRLF. Doubled quotes escape a quote.
Backslashes are literal. A bare carriage return outside quotes is a file error
because treating it as field content could silently join records.

The nine required headers can appear in any order. Trim and lowercase header names
for matching. A missing or repeated required header makes the mapping ambiguous.
Reject the whole file for that error, malformed quoting, invalid UTF-8, NUL bytes
or an oversized record. A missing value in an otherwise readable row affects only
that record.

### Normalize before comparing

| Field | Decision and consequence |
|---|---|
| Email | Trim surrounding ASCII whitespace and lowercase the entire address before PHP email validation. Case variants identify the same person, even in the local part. |
| Course code | Trim surrounding ASCII whitespace and uppercase ASCII letters. Preserve internal spaces, punctuation and non-ASCII letters so distinct codes stay distinct. |
| First and last names | Normalize each part to Unicode NFC, collapse Unicode whitespace and trim. Preserve spelling, case, accents and apostrophes. Keeping both columns avoids guessing where a compound name splits. The UI joins them for display. |
| Role and status | Trim and lowercase both. PostgreSQL text columns with `CHECK` constraints enforce the allowed values without requiring separate enum types. |
| Extra columns | Keep original values such as notes for review and export. Changing notes alone cannot trigger an update. |

### Report one reason per record

The CLI gives each row one reason code. The [validator](src/Import/RowValidator.php)
reports the first failure in this order.

| Priority | Condition | Reason |
|---|---|---|
| 1 | A required value is blank after normalization | `missing_field` |
| 2 | Role or status is outside the allowed set | `missing_field` |
| 3 | Email fails `FILTER_VALIDATE_EMAIL` | `invalid_email` |
| 4 | A timestamp cannot be resolved to one supported instant | `bad_date` |
| 5 | The end precedes the start | `ends_before_start` |

The allowed reasons have no code for an invalid role or status. Treat the required
field as unusable and include the field and original value in the detail. For example,
`role=Tutor` and a malformed email produce `skip/missing_field` with detail
`Invalid role: Tutor`. The email error can surface after the role is corrected.

### Resolve Auckland time without guessing

Accept local `YYYY-MM-DDTHH:MM`, optionally with seconds and then one to six
fractional digits. Reject offsets and `Z` because the input represents Auckland
wall time. Check calendar validity before conversion.

The [time converter](src/Import/AucklandTime.php) tries the offsets around the
local time and requires exactly one UTC instant to convert back to the input.

| Auckland input | Interpretation |
|---|---|
| `2026-04-05T02:30` | Occurs twice when clocks move back. Reject as ambiguous. |
| `2026-09-27T02:30` | Does not occur when clocks move forward. Reject as nonexistent. |
| `2026-03-11T09:00` | Resolves to `2026-03-10T20:00:00Z`. |

Reject conversions into UTC year 0000 because PostgreSQL cannot parse that year
in the emitted format. Validation can stop partway through a row, so rejected
records may contain both UTC values and original input.

Fixed-width UTC strings preserve chronological order in staging. PostgreSQL uses
`TIMESTAMPTZ(6)` and connections use UTC. Equal start and end times are valid
because the stated error is an end *before* the start.

## 3. Which version wins?

### Within one file, the first valid record wins unless roles conflict

Exclude invalid rows before grouping by normalized email and course. Any disagreement
on role overrides duplicate handling across the entire valid group. For example,
`student, student, teacher` yields three conflicts. If the teacher record has an
invalid date, it receives `bad_date`, the first student remains eligible and the
second student is a duplicate.

For a single role, compare every later timestamp with the **first valid timestamp**.
An older row receives `skip/stale_source`. An equal or newer row receives
`skip/duplicate_in_file`. Only the first record reaches the database comparison.
This follows the first-occurrence rule even if a later row is more recent.

### Across files, compare source timestamps and business values

The [importer](src/Import/Importer.php) compares names, role, status, start and end
times after normalization. The source timestamp determines freshness. Database audit
timestamps describe when the application wrote the row and never determine freshness.

| Incoming record compared with PostgreSQL | Decision | Effect |
|---|---|---|
| Key absent | `create/ok` | Insert one enrolment. |
| Older timestamp | `skip/stale_source` | Preserve the stored version. |
| Equal timestamp and identical values | `unchanged/ok` | Leave all values, including `updated_at`, untouched. |
| Equal timestamp and different values | `update/ok` | Accept the correction. The last applied export wins a tie. |
| Newer timestamp, even with identical values | `update/ok` | Advance the stored source timestamp to prevent an intermediate version overwriting it. |

**Why file boundaries matter.** Let 10, 15 and 20 represent increasing source
timestamps for one key and role.

| Starting state | Input | Result |
|---|---|---|
| Empty | One file with 10, 20, 15 | Create 10. Both later rows are duplicates of the first. |
| Stored 15 | One file with 10, 20 | Skip 10 as stale against the database. Skip 20 as a duplicate in the file. Keep 15. |
| Stored 15 | Two files, first 10 then 20 | Skip 10. The next file independently offers 20, so update to 20. |
| Stored 10 | File 20 with identical values, then file 15 with a changed name | Advance to 20, then reject the older correction. |

The reject detail identifies whether a stale row was compared with the first valid
record in the file or the stored enrolment.

## 4. How does apply protect the reviewed changes?

### One snapshot for reading, one transaction for writing

A CLI dry run or HTTP preview uses a read-only `REPEATABLE READ` transaction so
every batch sees the same database state. The transaction finishes before a person
reviews the results. A CLI dry run reserves no keys. A later CLI apply compares
against the database again.

Both apply paths use one `READ COMMITTED` transaction and acquire the same
transaction-level advisory lock before reading enrolments. A waiting importer can
therefore see the previous writer's commit when it starts comparing. All batches
commit together. An error in batch two rolls back batch one as well.

The simple lock serializes imports even for unrelated courses. This trades write
throughput for predictable ordering. It protects cooperating writers only. Direct
SQL writers can bypass it. The five-second lock timeout limits waiting for a lock,
not the total duration of an import.

### A web apply checks the stored values behind the preview

A preview records the business values used for comparison, including the source
timestamp, or the absence of a key. Generated IDs and audit timestamps are excluded.
Invalid rows, conflicts and in-file duplicates require no database lookup.

Under the lock, [apply](src/Preview/Preview.php) compares the line, action, reason
and stored snapshot before each batch write. Suppose a preview proposes changing
a stored name from Lin to Linh. Another import changes Lin to Lynn without advancing
the timestamp. Both comparisons would say `update/ok`. Comparing the stored name
detects the change and prevents the user from overwriting an edit they never saw.
A change to an unrelated enrolment has no effect.

| Situation | Response and recovery |
|---|---|
| A relevant key appeared, disappeared or changed | Roll back with HTTP 409. Refresh and review the new preview. |
| The lock timed out | Roll back with HTTP 503. Retry the same ID while valid. The snapshot is checked again. |
| The apply response was lost | The transaction may have committed. Refresh before deciding whether to retry. |
| The preview expired | Return HTTP 410. Upload the file again. |

An apply that changes data makes its own original preview stale. Reapplying the
file through a fresh preview reports unchanged rows. Reusing the old ID can return
409. These are different operations.

### Preview IDs isolate tabs

The [preview store](src/Preview/PreviewStore.php) publishes a completed SQLite
file by rename and reopens it read-only. Each ID contains an expiry timestamp and
128 random bits. Refresh copies the staged data with SQLite `VACUUM INTO`, replaces
the copied decisions and publishes a new ID. The original tab retains its own view.
This avoids re-uploading the CSV at the cost of disk space for each active version.

Previews expire 30 minutes after publication. Requests remove expired files, so
physical cleanup can lag on an idle server. A failed build normally removes its
pending file. Abrupt termination can leave temporary files until container removal.
Multiple hosts would require shared storage or routing requests to the same host.

The UI loads 25 records at a time and keeps counts, filters, rows and apply tied to
one ID. Filters affect the visible list only. The confirmation dialog shows totals
for the whole file. Refreshing through the app recomputes the preview. Reloading
the browser loses the in-memory ID.

## 5. How does the importer handle large files?

A role conflict on the final record can invalidate the first. Writing rows while
reading the CSV would require undoing earlier decisions. [File staging](src/Import/FileStage.php)
reads the input once and stores raw fields, normalized values and grouping information
in temporary SQLite tables on disk. PostgreSQL remains the persistent enrolment store.

Three limits address different sources of memory use.

- **One record.** Bound physical reads and reject a logical record over 1 MiB before
  decoding it. Count the header separately. Include delimiters, quotes and embedded
  newlines, excluding the initial BOM and final record separator. The 100 MiB HTTP
  file limit alone cannot protect a 128 MiB PHP process from a single huge field.
- **Incoming batches.** Process a batch after adding 500 records or reaching 1 MiB
  of normalized values and details, whichever comes first. The final row can take
  the batch over the byte threshold. Raw fields stay on disk during comparison.
- **Stored values.** Read comparison results in line order, one snapshot at a time.
  Even a short input file can replace hundreds of large names. Collecting all prior
  values in a PHP array exceeded the memory limit in a regression test.

The PostgreSQL driver may still buffer results outside PHP's allocator. The
[benchmark](README.md#observed-results) measures PHP allocation and samples temporary
file sizes. It does not measure total system memory or establish a worst-case bound
for every possible field distribution.

**Known database limit.** The input contract gives no maximum course code length.
Truncating a code could merge distinct courses. Preserve the complete normalized
key. A very large, poorly compressible key can exceed PostgreSQL's index limit even
within the CSV record limit. A preview can report `create` and the subsequent
insert can fail. The transaction then rolls back the whole file.

## 6. What can the caller rely on?

### CLI output and reject downloads

The CLI buffers ordered results on disk until the transaction succeeds. This keeps
a late database error from reporting earlier batches as successful. If writing
stdout fails after commit, the CLI returns exit code 1 and reports that the import
already committed. It closes the temporary stage and output file on exit.

The reject export streams every skip and conflict in input order. It preserves
original field values and notes, but quoting and line endings can change. Short
rows are padded and surplus fields get numbered columns. The exporter appends
`line`, `action`, `reason` and `detail`, repeatedly prefixing a name with `sync_`
if it collides with a trimmed, lowercased header.

### Reproducible local startup

Compose supplies local defaults. PHP requires `DB_HOST`, `DB_NAME`, `DB_USER` and
`DB_PASSWORD` from the environment. The port defaults to 5432 and SSL mode is optional.
See [configuration](README.md#configuration) for overrides.

A separate transaction-level advisory lock serializes schema creation so simultaneous
starts cannot race to create the same PostgreSQL objects. The course code constraint
uses the C collation for ASCII checks. Existing incompatible keys cause the schema
transaction to fail so an operator can resolve collisions explicitly.

The API image installs dependencies from `composer.lock`. The web build uses
`npm ci` with `package-lock.json`. Copying source into the images avoids a host
mount hiding installed dependencies. Rebuild after editing source. The API waits
for PostgreSQL and creates the schema before starting four PHP workers. Nginx
serves the Vite build and proxies API calls on the same origin. The stack is for
local use and provides no authentication.

## Where to verify these decisions

| Behaviour | Automated evidence |
|---|---|
| CSV boundaries, validation order, normalization, DST and conflicts | [FileStageTest](tests/Unit/FileStageTest.php) |
| Natural key, constraints and timestamp storage | [SchemaIntegrationTest](tests/Integration/Database/SchemaIntegrationTest.php) |
| Timestamp precedence, wide stored values, rollback and writer ordering | [ImportTest](tests/Integration/ImportTest.php) |
| Immutable previews, two tabs, expiry, retries and reject fields | [PreviewTest](tests/Integration/PreviewTest.php) |
| Browser filters, confirmation, refresh and large-file pagination | [Playwright tests](web/tests/import.spec.js) |
