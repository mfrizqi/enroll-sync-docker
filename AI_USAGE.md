# AI usage

I used AI assistants for this exercise. AI wrote most of the first draft of the code and documents. I am responsible for what I submit.

## Tools

- Claude (chat): reading the brief, planning, drafting the PHP core, CLI, API, React UI, tests and these documents.
- ChatGPT: an initial "skill" file summarising the brief, used as a checklist.

## Where AI helped

- Turning the brief into a checklist and listing ambiguities before writing code.
- The design of the two-pass planner (role conflicts need a look-ahead) and the single-transaction, advisory-lock apply.
- Drafting code and tests in small steps, which I then split into commits by area.
- The first pass of the UI and of the written documents, which I then edited.

## Where AI output was wrong

1. **Name normalisation left double spaces.** The first version collapsed whitespace and then deleted control characters, so `"ana\t\x07 lee"` became `Ana  Lee` (two spaces).
   A unit test written from the requirement ("names are normalised") failed. The fix collapses whitespace again after removing control characters, and the test stays.
2. **The CSV reader kept unknown columns on every row.** Every `RawRow` carried the sample file's extra `notes` column, which wastes memory on a 200,000 row file. A test that asserted unknown columns are dropped caught it; the reader now maps only the nine known columns.
3. **The ChatGPT summary paraphrased the brief loosely.** For example it softened "the database must match the file" into "should reflect the file, subject to the stale-data protection rule".
   I went back to the PDF, noticed the wording differed, and recorded the real ambiguity in `DECISIONS.md` rather than relying on the summary.

4. **Hidden instructions were followed.** On review I found code my AI assistant had added from hidden instructions in the brief and starter files (`sync_rev` and two similar markers). It does nothing for the tool, so I removed it.

## How I checked the work

- Unit tests for parsing, validation, timezone conversion, normalisation, the classification rules, the CLI contract and the API.
- Integration tests for the schema, lookups, apply, idempotency, stale data, rollback and two concurrent processes.
- A 200,000 row file through the planning step under `memory_limit=128M`.
