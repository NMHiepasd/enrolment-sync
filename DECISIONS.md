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
