# AI usage

I used OpenAI Codex throughout this project, from planning the import rules to
implementing the application, writing tests and drafting the documentation.
I reviewed the proposed behaviour, made decisions where the brief left room for
interpretation and tested the application myself.

## What Codex contributed

- **Import logic.** Codex proposed ways to handle ambiguous cases and wrote the
  shared PHP importer, including CSV parsing, Auckland time conversion, SQLite
  staging and PostgreSQL comparison and writes.
- **Interfaces and setup.** Codex implemented the CLI, HTTP endpoints, React and
  TypeScript interface, and Docker Compose setup.
- **Testing and review.** Codex wrote and ran PHPUnit and Playwright tests and
  built the 200,000-record benchmark. Separate Codex agents reviewed the changes
  against the brief and flagged cases for reproduction.
- **Documentation.** Codex drafted and revised the [README](README.md),
  [design decisions](DECISIONS.md) and this disclosure.

## Where the AI-generated implementation needed correction

### A small import could exhaust PHP memory

The first memory fix limited the size of incoming batches. A second Codex review
pointed out that the values already in PostgreSQL could be much larger than the
incoming replacements.

Codex reproduced the problem with 165 stored first names of 800 KiB each and a CSV
that replaced each name with `Linh`. The CLI exhausted its 128 MiB PHP memory limit
because `fetchAll()` collected the entire batch of stored values in a PHP array.

Codex changed the [importer](src/Import/Importer.php) to read the comparison results
one at a time in record order. The [regression test](tests/Integration/ImportTest.php)
`testShortIncomingRowsCanReplaceWideStoredValues` then passed under the same limit.
It checks both the 165 individual CLI results and the values saved in PostgreSQL.
The database driver can still buffer data outside PHP's memory accounting.

### The close button scrolled out of view

While reviewing the web app, I scrolled down in **Details** and found that I had
to scroll back to the top to reach the close button.
The existing browser test closed it with Escape, so it missed the problem.

Codex added [Playwright checks](web/tests/import.spec.js) that reproduced the issue
at widths of 390 and 1360 pixels, then moved the title and close button outside
the scrolling area. Both checks passed, and I repeated the interaction manually
to confirm I could close the dialog from the bottom.

## What I verified myself

I chose a 1 MiB limit per logical CSV record after reviewing the memory failure
caused by a single large field. This allows the importer to reject the file with
a clear error before writing any enrolments.

From a clean local clone, I started the Docker Compose stack and checked that
previewing the sample left PostgreSQL empty. I downloaded the four rejected rows,
applied the file in one tab and confirmed that the second tab required a refresh.
After restarting the stack and importing the same file through the CLI, the row
count stayed at 32 and the hash of the stored rows was unchanged.

I ran the full PHP suite (87 tests, 788 assertions), the coding standard check,
the TypeScript and Vite build, all six browser tests and the CLI benchmark.
The benchmark processed 200,000 records with a reported PHP peak allocation of
4 MiB during both dry run and apply.
