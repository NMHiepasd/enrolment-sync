# AI Usage

## Where AI Tools Helped

- **File processing** — Codex wrote behavioral fixtures before implementing CSV reading, Unicode normalization, Auckland time validation and SQLite grouping. Docker verification included a late role conflict, an invalid conflicting row, rollback after broken CSV and a separate run against the supplied sample.

- **Container & Composer setup:** Scaffolded the PHP 8.4 CLI image (`docker/php/Dockerfile`) with `intl`, `pdo_pgsql`, `pdo_sqlite`, and lockfile-based Composer installation (`composer.lock`), along with `.dockerignore` and Compose service wiring that avoids bind-mounting over `/app/vendor`.
- **Clean PHP 8.4 architecture:** Structured `DatabaseConfig`, `ConnectionFactory`, `SchemaManager`, and `ConsoleApplication` with `declare(strict_types=1);`, PSR-12 compliance, and explicit environment injection at `bin/sync` rather than global state.
- **Test coverage:** Generated unit tests for configuration validation and CLI error paths plus PostgreSQL 16 integration tests using isolated temporary schemas to verify schema idempotency, microsecond UTC `TIMESTAMPTZ(6)` preservation, unique key enforcement, and `CHECK` constraints.

## Where AI Output Needed Correcting

1. **Docker Compose `up --abort-on-container-exit` against the starter `web` placeholder:**
   - **What happened:** When verifying the clean-volume stack in Task 1 with `docker compose up --abort-on-container-exit --exit-code-from api`, the starter `web` service runs a one-shot `node -v` command and exits `0` immediately. Compose treated that exit as a signal to abort the stack, shutting down PostgreSQL before `db` completed initialization and became healthy.
   - **How it was noticed:** The test command exited non-zero with `dependency db failed to start` and `db-1 exited with code 137` in the Compose output.
   - **Correction:** Used `docker compose up -d db --wait` followed by `docker compose run --rm api php bin/sync create-schema` (or `docker compose up api`), and verified the full custom-credential initialization cleanly.

2. **Environment access in official `php:8.4-cli` containers (`getenv()` vs `$_ENV`):**
   - **What happened:** Official `php:8.4-cli` builds default `variables_order` to `"GPCS"` (excluding `"E"`), leaving `$_ENV` empty inside the container even when Docker Compose injects `DB_*` environment variables.
   - **How it was noticed:** Checked PHP runtime configuration and ensured the CLI composition root (`bin/sync`) captures environment variables via `getenv()` rather than `$_ENV`.

3. **CLI output during read failures.** Codex wrote the import tests and implementation.
   The first implementation let a PHP read notice leak into stdout on /proc/self/mem.
   The subprocess test caught the unexpected bytes. The CLI now converts staging warnings
   and notices into an exception, restores the handler and reports the failure on stderr.

4. **Independent CLI review.** A separate agent reviewed the starter-to-benchmark changes.
   It identified bare CR record loss and unchecked output writes. The predicted successful
   exit on a full device was inaccurate. The PHP 8.4 subprocess exited 255. Regression tests
   now require exit 1 and a diagnostic distinguishing dry run from committed writes.
   A PostgreSQL temporary table also confirmed the oversized index key limitation documented
   in DECISIONS.md. The reviewer checked the follow-up changes through 1a145e6.

5. **HTTP preview.** Codex proposed the routes, implemented SQLite snapshot publication
   and wrote tests using a real PHP server and multipart uploads. Checks included both
   upload limits, 200,000 records, expiry, original reject fields and a database change
   after preview. A separate host-side PowerShell check exercised the sample workflow.

6. **Apply and refresh.** Codex extended the HTTP tests before adding the routes.
   The test client now waits for server startup separately so curl cannot retry a 503
   behind the test's back. A four-worker server received two parallel sample applies.
   One committed and the other returned 409. Refresh then reported 32 unchanged.

7. **Web UI and browser checks.** Codex built the React client and Compose integration.
   The first browser assertion counted nine hidden detail rows alongside 25 visible rows.
   Scoping the check to the main table corrected the test. A separate mobile regression
   showed a 595-pixel row in a 390-pixel viewport. Stacking the fields on narrow screens
   brought the details control into view. Edge checks also covered a large file and two
   tabs. In addition to a simulated busy response, a manual Playwright run held the
   PostgreSQL advisory lock and observed HTTP 503 followed by 200 on retry.

8. **Final review and memory limits.** An independent agent flagged a large CSV record,
   UTC year underflow, ambiguous timestamp labels on rejected rows and an HTML error from
   the upload proxy. The first memory fix bounded incoming batches but overlooked larger
   stored values. A regression test replacing 165 stored names of 800 KiB each reproduced
   a PHP memory exhaustion error in fetchAll. Reading the ordered results one at a time
   passed the same test with the 128 MiB limit. The record limit and driver memory caveat
   are described in DECISIONS.md.
