# Decisions

The brief is short, so many cases are open. Each item says what the brief says, what I chose and why.
I ran the PHPUnit suite (86 tests), the frontend typecheck and build, and a 200,000 row mock file locally.

## Contradictions and gaps in the brief

**1. "After an import, the database must match the file."**
No action in the preview list deletes anything, and a partial export would wipe valid data.
Chosen: upsert only. Every valid row ends up reflected in the database (unless stored data is newer); rows missing from the file are left alone.
A "full sync" mode could be added later as an explicit flag with its own preview action.

**2. Reason codes only cover some outcomes.**
There is no code for update, unchanged, or "stale against the database".
Chosen: `update` and `unchanged` use reason `ok`. A row older than stored data is `skip` with reason `stale_source` (the brief defines that code for in-file rows; I reuse it).
The row carries a finer `detail` (`stale_vs_db`, or `in_file`) in the API and UI. The CLI JSON stays exactly as specified.

**3. Invalid role or status has no reason code.**
Chosen: reason `missing_field` in the CLI JSON, with `detail` `invalid_role` or `invalid_status` and a clear message in the API, UI and rejects file.

**4. "Dry run against an empty database."**
Chosen: if the `enrolments` table does not exist, a dry run treats it as empty instead of failing, so it works before `create-schema`.
If every row fails validation, the database is not contacted at all.

**5. Identity versus duplicate key.**
The brief says people are identified by email, duplicates are email + course + role, and conflicts are email + course with different roles.
Chosen: an enrolment is identified by (email, course). Role is an attribute that can change, enforced by `UNIQUE (email, course_code)`.
That makes the three rules consistent: after the conflict check, the duplicate key is effectively email + course.

**6. Duplicate resolution.**
"First occurrence wins" even if a later duplicate is newer; the later row is `duplicate_in_file`, or `stale_source` if it is older.
Comparison is always against the first occurrence (the one that wins), not the previous row.
This sits awkwardly with "the file is the source of truth", but I followed the brief literally. Easy to change in `ImportPlanner`.

**7. Validation versus file-level checks.**
As specified: validation first, and invalid rows take no part in duplicate or conflict detection. A role conflict marks every row of the group, including earlier ones, so planning needs two passes.
Reason precedence when a row has several problems: empty required field, invalid email, invalid role/status, bad date, end before start. All problems are still listed in the API, UI and rejects file.

**8. Stored versus incoming, beyond "older loses".**
Same timestamp with different content: update (not older, and the file is the source of truth).
Newer timestamp with identical content: update, so `source_updated_at` is kept current.
Identical in every field: unchanged and not written, which is what makes re-imports idempotent.

**9. "Apply must use the preview's decisions."**
Interpreted as: preview and apply run the same planner code, so there is no second implementation to drift.
Apply re-runs it inside the write transaction. If another import changed the database between preview and apply, apply reflects the database as it is then, not a stale snapshot. A guarded upsert is the final safety net.

**10. Optional MCP server: not implemented.** Time went into correctness and tests of the required parts.

## Data rules

**Required fields.** All nine columns must be non-empty after trimming, including `ends_at` (open-ended enrolments are not supported by the brief's contract).

**Email.** Trimmed (including non-breaking and zero-width spaces) and lower-cased. Valid means one `@`, a dot in the domain, at most 254 characters and `filter_var` approval.
I do not strip plus-tags or Gmail dots (that would merge different people), and internationalised addresses are not supported.

**Names.** Whitespace collapsed, control characters removed, curly apostrophes straightened. A word part (split on space, hyphen, apostrophe, period) is title-cased only if it is entirely upper or entirely lower case.
So `O'BRIEN` becomes `O'Brien`, but `McDonald` and `DeLuca` are left alone. Downside: `mcdonald` becomes `Mcdonald`, and `van der Berg` becomes `Van Der Berg`.

**Course code.** Trimmed and upper-cased. No format is enforced because the brief gives none.

**Role and status.** Trimmed and case-insensitive. Anything outside the allowed lists is invalid.

**Dates.** `YYYY-MM-DDTHH:MM[:SS]` (a space instead of `T` is accepted). Interpreted in Pacific/Auckland and stored as UTC `timestamptz`.
Rejected as `bad_date`: date-only values, fractional seconds, explicit offsets or `Z` (the brief says there is no offset), impossible dates, and times skipped by the daylight-saving change.
`ends_at` equal to `starts_at` is allowed. A time that occurs twice when clocks go back (for example 02:30 on 4 April 2027) resolves to its first occurrence, the daylight-time one, which matches the usual Python and Java convention. PHP's own default is the second occurrence, so this is made explicit and covered by a test.

## Files and parsing

- The delimiter is detected from the header line (comma, semicolon, tab or pipe). A UTF-8 BOM (also before a quoted header), CRLF or mixed line endings, a missing final newline, any column order and mixed-case headers are tolerated. Extra columns (the sample has `notes`) and extra cells on a row are ignored.
- Missing required columns fail the whole file with the column names listed.
- A line number counts data rows only (header excluded). A quoted field containing a line break is one row. Rows with no content at all (blank lines, or only delimiters and spaces, as spreadsheets often export) are skipped and do not use a number.
- Short rows are read with missing fields, then rejected as `missing_field`. Extra cells on a row are ignored.
- Bytes that are not valid UTF-8 are read as Windows-1252 instead of failing. This is a guess for files from older exporters. UTF-16 files are refused with a message asking for UTF-8, because they cannot be parsed safely.

## Concurrency, failure and memory

- An import runs in one transaction. Any failure rolls everything back, so the database is never left half-imported.
- Imports are serialised with a transaction-level advisory lock. A second import waits up to 30 seconds, then fails cleanly (HTTP 409) without writing.
- Writes are batched upserts with `WHERE stored.source_updated_at <= incoming.source_updated_at`, so an older value can never overwrite a newer one even if something outside the lock writes meanwhile.
- Database constraints back up the application rules: unique identity, valid role and status, ordered dates, normalised email and course.
- Memory is bounded by distinct enrolments, not rows (see README). Measured on a 200,000 row file under `memory_limit=128M`: apply took about 21 seconds with a 45 MB peak, re-importing the same file reported 200,000 unchanged, and two imports started at the same time finished with 200,000 unique rows and no errors.
- Names are stored on each enrolment, with no separate people table. The same email can therefore carry different name spellings in different courses. A people table would need its own stale-data rule; I chose the simpler model.

## Interfaces

- CLI JSON ends with a newline. Text is the default format. Apply with `--format=json` prints a summary object because the brief only defines the dry-run shape.
- Diagnostics go to a JSON-lines log file rather than stderr, so `2>&1 | jq` still works. User-facing errors are one short line on stderr without stack traces or connection details.
- Uploaded files and previews are stored on disk for 24 hours so that apply uses the exact file that was reviewed and the UI can page through large previews.
- `rejects.csv` contains rows with data problems (validation failures and role conflicts), with the original values plus line, action, reason and a message. Duplicates and stale rows are expected noise and are not included. Cells are not escaped against spreadsheet formulas, so the file can be fixed and re-uploaded as is.
- No authentication on the API; out of scope for this exercise.

## User interface

- The preview table is paged and filtered by the server (50 rows per page), so the browser never holds a large file.
- Each page or filter change scans the stored preview file from the start, so very large files get slower. Search covers email only.
- Status is shown with an icon and text, not colour alone. Rows have a coloured left edge so a long file can be scanned by eye, and the proportion bar doubles as a filter.
- Light, dark and system themes. Glass styling is used on chrome and grouping panels; the data table stays solid so rows remain easy to read.
- Not built: column sorting, exporting a filtered view, and automated UI tests.

## Known limitations

- Encodings other than UTF-8 and Windows-1252 are not detected (UTF-16 is refused). A delimiter is chosen by counting characters in the header line, so a header that itself contains quoted delimiters could be misread.
- The cases listed under the UI section are not built, and there are no automated UI tests.
